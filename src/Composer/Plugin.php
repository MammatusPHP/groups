<?php

declare(strict_types=1);

namespace Mammatus\Groups\Composer;

use Mammatus\Groups\Attributes\Group as GroupAttribute;
use Mammatus\Groups\Contracts\LifeCycleHandler as LifeCycleHandlerContract;
use Mammatus\Groups\Fallback\DealingWIthLife;
use Mammatus\Groups\Type;
use RuntimeException;
use WyriHaximus\Composer\GenerativePluginTooling\Filter\Class\HasAttributes;
use WyriHaximus\Composer\GenerativePluginTooling\Filter\Class\ImplementsInterface;
use WyriHaximus\Composer\GenerativePluginTooling\Filter\Operators\LogicalOr;
use WyriHaximus\Composer\GenerativePluginTooling\Filter\Package\ComposerJsonHasItemWithSpecificValue;
use WyriHaximus\Composer\GenerativePluginTooling\GenerativePlugin;
use WyriHaximus\Composer\GenerativePluginTooling\Helper\Remove;
use WyriHaximus\Composer\GenerativePluginTooling\Helper\TwigFile;
use WyriHaximus\Composer\GenerativePluginTooling\Item as ItemContract;
use WyriHaximus\Composer\GenerativePluginTooling\LogStages;

use function array_filter;
use function array_key_exists;
use function array_unshift;
use function ksort;
use function sprintf;
use function str_increment;

use const SORT_STRING;

final class Plugin implements GenerativePlugin
{
    public static function name(): string
    {
        return 'mammatus/groups';
    }

    public static function log(LogStages $stage): string
    {
        return match ($stage) {
            LogStages::Init => 'Locating groups',
            LogStages::Error => 'An error occurred: %s',
            LogStages::Collected => 'Found %d group(s)',
            LogStages::Completion => 'Generated static abstract Groups manager and Groups list in %s second(s)',
        };
    }

    /** @inheritDoc */
    public function filters(): iterable
    {
        yield new ComposerJsonHasItemWithSpecificValue('mammatus.has-groups', true);
        yield from LogicalOr::create(
            new ImplementsInterface(LifeCycleHandlerContract::class),
            new HasAttributes(GroupAttribute::class),
        );
    }

    /** @inheritDoc */
    public function collectors(): iterable
    {
        yield new Collector();
    }

    public function compile(string $rootPath, ItemContract ...$items): void
    {
        $items = array_filter($items, static fn (ItemContract $item): bool => ! ($item instanceof LifeCycleHandler && $item->lifeCycleHandler === DealingWIthLife::class));

        Remove::fileOnlyIfItExists($rootPath . '/src/Groups.php');
        Remove::fileOnlyIfItExists($rootPath . '/src/SpawnDaemons.php');

        $groups             = [];
        $daemons            = [];
        $daemonPropertyName = 'a';
        $hasNormalGroup     = false;

        foreach ($items as $item) {
            if (! ($item instanceof Group)) {
                continue;
            }

            $groups[$item->group->name] = ['group' => $item, 'handlers' => []];
            if ($item->group->type !== Type::Normal) {
                continue;
            }

            $hasNormalGroup = true;
        }

        if (! $hasNormalGroup) {
            Remove::directoryContentsOnlyIfItExists($rootPath . '/src/Fallback');

            $groups += ['app' => ['group' => new Group(new GroupAttribute(Type::Normal, 'app')), 'handlers' => []]];
            array_unshift($items, new LifeCycleHandler(DealingWIthLife::class));

            TwigFile::render(
                $rootPath . '/etc/generated_templates/DealingWIthLife.php.twig',
                $rootPath . '/src/Fallback/DealingWIthLife.php',
                [],
            );
        }

        foreach ($items as $item) {
            if (! ($item instanceof LifeCycleHandler)) {
                continue;
            }

            $groupName = $item->lifeCycleHandler::group();
            if (! array_key_exists($groupName, $groups)) {
                throw new RuntimeException(sprintf('Life cycle handler %s is in group "%s", but no class in a package with extra.mammatus.has-groups set to true declares that group with #[%s]', $item->lifeCycleHandler, $groupName, GroupAttribute::class));
            }

            // Sorted, so the generated code doesn't depend on the order the classes were found in
            $groups[$groupName]['handlers'][$item->lifeCycleHandler] = $item;
            ksort($groups[$groupName]['handlers']);
        }

        // As strings, PHP turns group names like '9' into integers that don't sort consistently with names like '1a'
        ksort($groups, SORT_STRING);

        TwigFile::render(
            $rootPath . '/etc/generated_templates/Groups.php.twig',
            $rootPath . '/src/Groups.php',
            ['groups' => $groups, 'loopUpMap' => $this->buildLoopUpMap($groups)],
        );

        foreach ($groups as $group) {
            if ($group['group']->group->type !== Type::Daemon) {
                continue;
            }

            foreach ($group['handlers'] as $handler) {
                $daemons[$daemonPropertyName] = $handler;
                $daemonPropertyName           = str_increment($daemonPropertyName);
            }
        }

        TwigFile::render(
            $rootPath . '/etc/generated_templates/SpawnDaemons.php.twig',
            $rootPath . '/src/SpawnDaemons.php',
            ['daemons' => $daemons],
        );
    }

    /**
     * @param array<string, array{group: Group, handlers: array<string, LifeCycleHandler>}> $groups
     *
     * @return array<string, array<int, string>>
     */
    private function buildLoopUpMap(array $groups): array
    {
        $normals = [];
        foreach ($groups as $group) {
            if ($group['group']->group->type !== Type::Normal) {
                continue;
            }

            $normals[] = $group['group']->group->name;
        }

        // A daemon runs in every normal group, while a normal group runs in its own and no other
        $loopUpMap = [];
        foreach ($groups as $group) {
            $loopUpMap[$group['group']->group->name] = $group['group']->group->type === Type::Daemon ? $normals : [$group['group']->group->name];
        }

        return $loopUpMap;
    }
}

<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class ToolsforFiveMProvider extends ExtensionProvider
{
    public const array RIGHTS = ['view', 'resources', 'install', 'permissions', 'people', 'versions'];

    public function boot(): void
    {
        $this->loadExtensionTranslations();
        // The activity log of the panel only reads its own language files. This adds ours.
        $loader = $this->app->make('translator')->getLoader();
        if (method_exists($loader, 'addPath')) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $say = fn (string $key): string => (string) trans("ext-cfxtools::settings.$key");
        $this->registerPermissions($say('rights'), array_combine(self::RIGHTS, array_map(fn (string $right): string => $say("right_$right"), self::RIGHTS)));
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), [
            Setting::make('eggs', 'eggs', [])->list(['max:191'], 100)->label($say('eggs'))->help($say('eggs_help')),
            Setting::make('mb', 'mb', 100, ['integer', 'between:1,200'])->field('number')->label($say('mb'))->help($say('mb_help')),
            Setting::make('reach', 'reach', '', ['nullable', 'string', 'max:190', 'regex:/^[A-Za-z0-9.\-:\[\]]*$/'])->label($say('reach'))->help($say('reach_help')),
        ]));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        // The menu of every server asks this: it goes along with the panel's own answer.
        Along::with($this->id(), fn (User $user, Server $server): array => ['fits' => $user->can('ext.cfxtools.view', $server) && Place::fits($server)]);
        $this->registerSchedule(fn (Schedule $schedule) => $schedule->call(Installer::tidy(...))->name('cfxtools:tidy')->hourlyAt(crc32($this->id()) % 60)->when(Installer::left(...)));
    }
}

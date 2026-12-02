<?php

declare(strict_types=1);

namespace SchoolOsAdapter\GoogleWorkspace\Tests;

use PHPUnit\Framework\TestCase;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarProvider;
use SchoolOs\ModuleApi\ExternalDirectory\DirectoryProvider;
use SchoolOs\ModuleTestkit\BoundaryCheck;
use SchoolOs\ModuleTestkit\FakeSettings;
use SchoolOs\ModuleTestkit\RecordingRegistrar;
use SchoolOsAdapter\GoogleWorkspace\GoogleCalendarProvider;
use SchoolOsAdapter\GoogleWorkspace\GoogleDirectoryProvider;
use SchoolOsAdapter\GoogleWorkspace\GoogleWorkspaceModule;

/** What the module registers, and that it stays inside the module API. */
final class GoogleWorkspaceModuleTest extends TestCase
{
    public function testItRegistersACalendarAndADirectoryProviderAndTheirSettingsOnly(): void
    {
        $module = new GoogleWorkspaceModule();
        $this->assertSame('google_workspace', $module->manifest()->name);
        $this->assertSame([], $module->manifest()->tables);
        $registrar = RecordingRegistrar::of($module);
        $this->assertCount(2, $registrar->integrationAdapters);
        [$calendar, $directory] = $registrar->integrationAdapters;
        $this->assertSame(['google_workspace.calendar', CalendarProvider::FUNCTION, CalendarProvider::VERSION, GoogleCalendarProvider::class],
            [$calendar->provider, $calendar->function, $calendar->version, $calendar->adapter]);
        $this->assertSame([CalendarProvider::PERSONAL, CalendarProvider::ATTENDEES, CalendarProvider::NOTIFY, CalendarProvider::VERSIONS,
            CalendarProvider::CHANGES, CalendarProvider::SERIES], $calendar->capabilities);
        $this->assertSame(['google_workspace.directory', DirectoryProvider::FUNCTION, DirectoryProvider::VERSION, GoogleDirectoryProvider::class],
            [$directory->provider, $directory->function, $directory->version, $directory->adapter]);
        $this->assertSame(DirectoryProvider::CAPABILITIES, $directory->capabilities);
        $this->assertSame(['api_url', 'instance', 'shared_account', 'writable', 'zone', 'id_namespace', 'legacy_marker', 'muted_color', 'strong_color',
            'directory_api_url', 'groups_settings_api_url', 'directory_admin', 'directory_domains'], array_keys($registrar->settings));
        $this->assertSame([[], [], [], [], [], []], [$registrar->routes, $registrar->jobs, $registrar->mainModules, $registrar->integrationFunctions,
            $registrar->studentPortalModules, $registrar->roles]);
    }

    public function testTheDefaultsOnlyRead(): void
    {
        $settings = FakeSettings::of(new GoogleWorkspaceModule());
        $this->assertSame(['https://www.googleapis.com/calendar/v3/', 'default', '', [], 'UTC', '', ''],
            [$settings->string('api_url'), $settings->string('instance'), $settings->string('shared_account'), $settings->get('writable'),
                $settings->string('zone'), $settings->string('id_namespace'), $settings->string('legacy_marker')]);
        // the directory: nothing is the organisation's until its domains are named, and the service account acts as itself
        $this->assertSame(['https://admin.googleapis.com/admin/directory/v1/', 'https://www.googleapis.com/groups/v1/groups/', '', []],
            [$settings->string('directory_api_url'), $settings->string('groups_settings_api_url'), $settings->string('directory_admin'), $settings->get('directory_domains')]);
    }

    public function testItUsesOnlyTheModuleApi(): void
    {
        $this->assertSame([], BoundaryCheck::package(dirname(__DIR__)));
    }
}

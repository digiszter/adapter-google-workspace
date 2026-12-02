<?php

declare(strict_types=1);

namespace SchoolOsAdapter\GoogleWorkspace;

use SchoolOs\ModuleApi\ExternalCalendar\CalendarProvider;
use SchoolOs\ModuleApi\Integration\Adapters;
use SchoolOs\ModuleApi\Integration\IntegrationAdapter;
use SchoolOs\ModuleApi\Manifest;
use SchoolOs\ModuleApi\Module;
use SchoolOs\ModuleApi\Registrar;
use SchoolOs\ModuleApi\Settings\Setting;

/**
 * The Google Workspace adapter of School OS's `core.calendar` function: one in-process provider,
 * `google_workspace.calendar`, on the Google Calendar API through a service account (with domain-wide delegation for
 * the personal calendars). No table, no screen, no job: the host's calendar sync drives it once the installation binds
 * it (`adapters.core.calendar.<instance>`, with the binding's token grant, `auth`).
 */
final class GoogleWorkspaceModule implements Module
{
    public const NAME = 'google_workspace';
    public const PROVIDER = self::NAME.'.calendar';
    public const CAPABILITIES = [CalendarProvider::PERSONAL, CalendarProvider::ATTENDEES, CalendarProvider::NOTIFY, CalendarProvider::VERSIONS,
        CalendarProvider::CHANGES, CalendarProvider::SERIES];

    public function manifest(): Manifest
    {
        return new Manifest(self::NAME);
    }

    public function register(Registrar $registrar): void
    {
        $registrar->integrationAdapter(new IntegrationAdapter(self::PROVIDER, CalendarProvider::FUNCTION, CalendarProvider::VERSION,
            GoogleCalendarProvider::class, self::CAPABILITIES));
        $registrar->setting('api_url', Setting::string()->pattern('~^https://[^\s/?#@]+/([^\s?#]*/)?$~')
            ->default('https://www.googleapis.com/calendar/v3/')->describe('the Calendar API\'s base address (ending in /); the binding\'s endpoints allow it'));
        $registrar->setting('instance', Setting::string()->pattern('/^[a-z][a-z0-9_]{0,39}$/')->default(Adapters::DEFAULT)
            ->example('porter')->describe('the binding instance of core.calendar it serves (adapters.core.calendar.<instance>)'));
        $registrar->setting('shared_account', Setting::string()->pattern('/^([^@\s]+@[^@\s]+\.[^@\s]+)?$/')->default('')
            ->example('calendar-robot@example.org')->describe('the account it writes the shared calendars as (the token grant must allow it); empty: the service account itself'));
        $registrar->setting('writable', Setting::listOf(Setting::string()->pattern('/^[\x21-\x7E]{1,255}$/'))->default([])
            ->example(['porter@group.calendar.example.org', '@example.org'])
            ->describe('the calendars it may write: a shared calendar\'s id, a person\'s address, or @<domain> for every person of the domain; empty: it only reads'));
        $registrar->setting('zone', Setting::string()->nonEmpty()->default('UTC')->example('Europe/Budapest')
            ->describe('the time zone of a read timed event that names none'));
        $registrar->setting('id_namespace', Setting::string()->pattern('/^[a-z0-9_]{0,32}$/')->default('')
            ->describe('mixed into the ids of the events it creates, so that two installations writing one calendar never collide; empty: none (the ids the former built-in writer used)'));
        $registrar->setting('legacy_marker', Setting::string()->pattern('/^([a-z][a-z0-9_]{0,31})?$/')->default('')
            ->describe('the private property a former writer marked its events with (its value: the owner); such an event at its key\'s id is taken over, and new events carry it too, so that the former writer can take them back; empty: none'));
        $registrar->setting('muted_color', Setting::string()->pattern('/^[0-9]{1,2}$/')->default('8')->describe('the event colour of the muted tone'));
        $registrar->setting('strong_color', Setting::string()->pattern('/^[0-9]{1,2}$/')->default('6')->describe('the event colour of the strong tone'));
    }
}

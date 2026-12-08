<?php
declare(strict_types=1);

/**
 * The words Milepost uses with technicians and MSP administrators (audit D, section 2), kept beside
 * operator_language.php, which turns raw alert data into those words.
 *
 * mp_glossary()['use'] is the decided vocabulary. mp_glossary()['retired'] lists words and phrases that
 * must not come back in staff-facing text, each with what to say instead and the phrases where the old
 * word is still right (a product's own name, a pinned shared-menu label).
 *
 * tests/repo/retired_words.test.js reads the 'retired' list below as text and fails when a page, view or
 * script gains a retired word. The words already there are counted in
 * tests/repo/retired_words_baseline.json, and those counts may only go down. Keep each retired entry on one
 * line, in the form shown, so the guard can read it.
 *
 * Presentation only: nothing here changes data, permissions or what a page does.
 */
function mp_glossary(): array
{
    return [
        'use' => [
            'computer'            => 'A Windows, Mac or Linux computer Milepost manages. "Device" only where phones, tablets or network equipment are included; "Milepost agent" only for the installed program.',
            'client'              => 'A business the MSP supports. A site is one of its locations.',
            'alert'               => 'One monitored condition that fired. It has a severity and a state. Network incidents are alerts too.',
            'Needs attention'     => 'The one list a technician works from. Its rows are items.',
            'updates'             => 'Operating system and app updates, on every screen. Update plans, update rules.',
            'Connect'             => 'The button that opens a remote session. "Remote access" is the noun for readiness and setup.',
            'Home'                => 'The first screen.',
            'Team'                => 'The people of an MSP. One of them is a teammate; the roles are Administrator and Technician.',
            'Protection'          => 'The security area. Bitdefender is named inside it as the product in use.',
            'Scripts and fixes'   => 'Scripts, scheduled tasks and automatic fixes (scripts an alert starts).',
            'Health board'        => 'The wallboard of every computer\'s health.',
            'Recent computers'    => 'The computers seen most recently, on Home.',
            'Westy settings'      => 'What Westy may do for the team.',
        ],
        // retired word or phrase => [say instead, [phrases that keep it], case-sensitive]
        'retired' => [
            'endpoint'            => ['computer', ['Endpoint protection', 'Endpoint Protection'], false],
            'machine'             => ['computer', [], false],
            'customer'            => ['client', ['Customer portal data is unavailable right now', 'Load customer portal data', 'Customer location', 'Customer-wide', 'Choose the UniFi site for this customer to start monitoring'], false],
            'tenant'              => ['your team, or another MSP', [], false],
            'patch'               => ['update', [], false],
            'Remote In'           => ['Connect', [], false],
            'Dashboard'           => ['Home', [], false],
            'Techs'               => ['Team, or technicians', [], true],
            'Users & Techs'       => ['Team', [], false],
            'Computer security'   => ['Protection', [], false],
            'Endpoint security'   => ['Protection', [], false],
            'Automatic Fixes'     => ['Scripts and fixes', [], true],
            'Automation Assistant' => ['Script assistant', [], false],
            'NOC'                 => ['Health board', [], true],
            'fleet'               => ['all computers', [], false],
            'Westy capabilities'  => ['Westy settings', [], false],
            'workspace'           => ['the MSP\'s name, or what the area holds', ['Technician Workspace'], false],
            'Review issue'        => ['Review', [], false],
        ],
    ];
}

<?php

/*
 * New-ticket alarm sounds. The front end synthesises the built-in keys itself; uploaded sounds are
 * addressed as "upload:<id>" and live on the private local disk under ringtones/.
 */
return [

    /* Built-in sound key => readable name. Keep this in sync with the front-end synthesiser. */
    'builtin' => [
        'chime' => 'Chime',
        'bell' => 'Bell',
        'beep' => 'Beep',
        'ding-dong' => 'Ding-dong',
        'alert' => 'Alert',
    ],

    /* Fallback for every field a user and the user's department leave unset. */
    'defaults' => [
        'sound' => 'chime',
        'sound_urgent' => 'alert',
        'sound_followup' => 'ding-dong',
        'volume' => 60,
        'repeat' => false,
        'enabled' => true,
    ],

    'upload' => [
        'disk' => 'local',
        'directory' => 'ringtones',
        'max_kilobytes' => 500,

        /* Real content type (finfo) => the stored mime and file extension. */
        'types' => [
            'audio/mpeg' => ['mime' => 'audio/mpeg', 'extension' => 'mp3'],
            'audio/mp3' => ['mime' => 'audio/mpeg', 'extension' => 'mp3'],
            'audio/ogg' => ['mime' => 'audio/ogg', 'extension' => 'ogg'],
            'application/ogg' => ['mime' => 'audio/ogg', 'extension' => 'ogg'],
            'audio/wav' => ['mime' => 'audio/wav', 'extension' => 'wav'],
            'audio/x-wav' => ['mime' => 'audio/wav', 'extension' => 'wav'],
            'audio/wave' => ['mime' => 'audio/wav', 'extension' => 'wav'],
            'audio/vnd.wave' => ['mime' => 'audio/wav', 'extension' => 'wav'],
        ],
    ],

];

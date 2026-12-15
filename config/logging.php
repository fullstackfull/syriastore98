<?php

use App\Support\Logging\SecurityLogLevel;
use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogUdpHandler;
use Monolog\Processor\PsrLogMessageProcessor;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Log Channel
    |--------------------------------------------------------------------------
    |
    | This option defines the default log channel that gets used when writing
    | messages to the logs. The name specified in this option should match
    | one of the channels defined in the "channels" configuration array.
    |
    */

    'default' => env('LOG_CHANNEL', 'stack'),

    /*
    |--------------------------------------------------------------------------
    | Deprecations Log Channel
    |--------------------------------------------------------------------------
    |
    | This option controls the log channel that should be used to log warnings
    | regarding deprecated PHP and library features. This allows you to get
    | your application ready for upcoming major versions of dependencies.
    |
    */

    'deprecations' => [
        'channel' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),
        'trace' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Log Channels
    |--------------------------------------------------------------------------
    |
    | Here you may configure the log channels for your application. Out of
    | the box, Laravel uses the Monolog PHP logging library. This gives
    | you a variety of powerful log handlers / formatters to utilize.
    |
    | Available Drivers: "single", "daily", "slack", "syslog",
    |                    "errorlog", "monolog",
    |                    "custom", "stack"
    |
    */

    'channels' => [
        /*
         * THE DEFAULT DESTINATION. `P01-F7`, changed 2026-12-06 -- `daily`, not `single`.
         *
         * IT WAS AN UNBOUNDED FILE ON A PRODUCTION DISK. The stack resolved to `single`, i.e.
         * `storage/logs/laravel.log` with no `days`, so the one file every security line in
         * `docs/security/P01-OBSERVABILITY-INVENTORY.md` lands in grew without limit and without
         * rotation, for the life of the deployment -- while a correctly configured rotating
         * channel sat three lines below it, used by nothing. That is not a question for anybody:
         * a growing-forever log is a configuration defect whose right answer was already in the
         * file.
         *
         * The path is unchanged, so an operator looking in the place the inventory names still
         * finds today's lines: the `daily` driver writes `laravel-YYYY-MM-DD.log` beside it.
         * `single` is kept defined, because `emergency` and other callers may name it and removing
         * a channel is a wider change than fixing the default.
         */
        'stack' => [
            'driver' => 'stack',
            'channels' => ['daily', 'larabug'],
            'ignore_exceptions' => false,
        ],

        'single' => [
            'driver' => 'single',
            'path' => storage_path('logs/laravel.log'),
            'level' => SecurityLogLevel::clamped(env('LOG_LEVEL', 'debug')),
            'replace_placeholders' => true,
        ],

        'daily' => [
            'driver' => 'daily',
            'path' => storage_path('logs/laravel.log'),
            'level' => SecurityLogLevel::clamped(env('LOG_LEVEL', 'debug')),
            /*
             * THIRTY DAYS, and the reason in one line: thirty days is the longest window the
             * product itself gives a question about a security or money line -- the order-document
             * token's 30-day life and the return window both sit inside it -- so a line is kept
             * for exactly as long as the thing it explains can still be asked about, and no longer.
             * It was 14, which is shorter than those windows; longer than 30 multiplies a
             * debug-level day's volume with no question left to answer.
             */
            'days' => 30,
            'replace_placeholders' => true,
        ],

        'slack' => [
            'driver' => 'slack',
            'url' => env('LOG_SLACK_WEBHOOK_URL'),
            'username' => 'Laravel Log',
            'emoji' => ':boom:',
            'level' => env('LOG_LEVEL', 'critical'),
            'replace_placeholders' => true,
        ],

        'papertrail' => [
            'driver' => 'monolog',
            // Floored for the same reason as `daily`: `LOG_CHANNEL` can name this channel, and a
            // destination that silently drops `warning` drops the whole security inventory.
            'level' => SecurityLogLevel::clamped(env('LOG_LEVEL', 'debug')),
            'handler' => env('LOG_PAPERTRAIL_HANDLER', SyslogUdpHandler::class),
            'handler_with' => [
                'host' => env('PAPERTRAIL_URL'),
                'port' => env('PAPERTRAIL_PORT'),
                'connectionString' => 'tls://'.env('PAPERTRAIL_URL').':'.env('PAPERTRAIL_PORT'),
            ],
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'stderr' => [
            'driver' => 'monolog',
            // Floored: see `daily`. `LOG_CHANNEL` can name this channel.
            'level' => SecurityLogLevel::clamped(env('LOG_LEVEL', 'debug')),
            'handler' => StreamHandler::class,
            'formatter' => env('LOG_STDERR_FORMATTER'),
            'with' => [
                'stream' => 'php://stderr',
            ],
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'syslog' => [
            'driver' => 'syslog',
            // Floored: see `daily`. `LOG_CHANNEL` can name this channel.
            'level' => SecurityLogLevel::clamped(env('LOG_LEVEL', 'debug')),
            'facility' => LOG_USER,
            'replace_placeholders' => true,
        ],

        'errorlog' => [
            'driver' => 'errorlog',
            // Floored: see `daily`. `LOG_CHANNEL` can name this channel.
            'level' => SecurityLogLevel::clamped(env('LOG_LEVEL', 'debug')),
            'replace_placeholders' => true,
        ],

        'null' => [
            'driver' => 'monolog',
            'handler' => NullHandler::class,
        ],

        'emergency' => [
            'path' => storage_path('logs/laravel.log'),
        ],

        'larabug' => [
            'driver' => 'larabug',
        ],

        'API_log' => [
            'driver' => 'daily',
            'path' => storage_path('logs/api.log'),
            'level' => 'debug',
            'days' => 15,
        ],
        'PayTabs' => [
            'driver' => 'single',
            'path' => storage_path('logs/paytabs.log'),
            'level' => 'info',
        ],
    ],

];

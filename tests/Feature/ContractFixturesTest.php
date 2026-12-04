<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Alerts\Alert;
use RoundlyConsulting\Alerts\CheckResult;
use RoundlyConsulting\Alerts\DataTransferObjects\ScheduleHealthCheckData;
use RoundlyConsulting\Alerts\Enums\Status;
use RoundlyConsulting\Alerts\Exceptions\InvalidCronExpression;
use RoundlyConsulting\Alerts\Facades\Health;
use RoundlyConsulting\Alerts\HealthCheck;
use RoundlyConsulting\Alerts\HealthCheckRun;
use RoundlyConsulting\Alerts\Notifications\HealthCheckFailedNotification;
use RoundlyConsulting\Alerts\Support\CronSchedule;
use RoundlyConsulting\Alerts\Support\Identity;
use RoundlyConsulting\Alerts\Tests\Models\Team;

/*
 * The contract fixtures the Rust twin (alerts-for-rust-laravel) copies byte-identical: the
 * package tables' SQLite schema, the frozen identity hashes, the cron evaluator's answers and
 * the wire shapes of a fixed scenario (report, health endpoint, scheduled row, stored message,
 * default notification). Run with ALERTS_WRITE_CONTRACT=1 to rewrite them.
 */

function alertsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('ALERTS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/**
 * Compares a fixture by content with object keys sorted: PostgreSQL and MySQL store a JSON
 * column with their own key order, so only SQLite reproduces the fixture byte for byte.
 */
function alertsContractUnordered(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    expect(alertsSortKeys(json_decode($actual, true, flags: JSON_THROW_ON_ERROR)))
        ->toBe(alertsSortKeys(json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)), "contract fixture [{$name}]");
}

function alertsSortKeys(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    $value = array_map(alertsSortKeys(...), $value);

    if (! array_is_list($value)) {
        ksort($value, SORT_STRING);
    }

    return $value;
}

/** @param array<mixed> $value */
function alertsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

it('matches the schema contract fixture', function (): void {
    // The fixture is the SQLite schema the Rust twin compares against; other engines report it differently.
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The schema fixture is the SQLite dump.');
    }

    $tables = [];

    foreach (['alert_silences', 'alerts', 'health_check_runs', 'health_checks'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));
        usort($foreignKeys, static fn (array $a, array $b): int => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    alertsContract('schema.sqlite.json', alertsContractJson($tables));
});

it('matches the identity contract fixture', function (): void {
    $silences = [];

    foreach ([
        ['db', null, null],
        ['db', 'team', 5],
        ['db', 'team', '5'],
        ['*', 'App\\Models\\User', 42],
        ['čaj/☕ "x"', null, null],
    ] as [$key, $type, $id]) {
        $silences[] = ['key' => $key, 'type' => $type, 'id' => $id, 'hash' => Identity::silence($key, $type, $id)];
    }

    $schedules = [];

    foreach ([
        ['team', 5, 'http_ping', [], []],
        ['team', '5', 'error_rate', ['service'], ['service' => 'api']],
        ['server', 7, 'error_rate', ['c', 'a', 'b'], ['a' => true, 'b' => 7, 'd' => 'ignored']],
        ['server', 7, 'error_rate', ['flag'], ['flag' => false]],
        ['server', 7, 'error_rate', ['ratio'], ['ratio' => 1.5]],
        ['App\\Models\\User', 1, 'čaj', ['name'], ['name' => 'Ján/☕']],
    ] as [$type, $id, $check, $uniqueBy, $meta]) {
        $discriminators = Identity::discriminators($check, $uniqueBy, $meta);

        $schedules[] = [
            'type' => $type,
            'id' => $id,
            'check' => $check,
            'unique_by' => $uniqueBy,
            'meta' => $meta,
            'discriminators' => $discriminators,
            'hash' => Identity::schedule($type, $id, $check, $discriminators),
        ];
    }

    alertsContract('identity.json', alertsContractJson(['silences' => $silences, 'schedules' => $schedules]));
});

it('matches the cron contract fixture', function (): void {
    $instants = [
        '2026-01-05 00:00',
        '2026-01-15 09:30',
        '2026-02-15 00:00',
        '2026-03-01 00:05',
        '2026-07-05 02:30',
        '2026-12-31 23:59',
    ];

    $windows = [
        ['2026-01-05 00:01', '2026-01-05 00:10'],
        ['2026-01-01 00:00', '2026-01-31 23:59'],
        ['2026-07-04 00:00', '2026-07-06 00:00'],
        ['2026-02-15 00:00', '2026-02-15 00:00'],
    ];

    $expressions = [];

    foreach ([
        '* * * * *',
        '*/5 * * * *',
        '5/15 * * * *',
        '1-30/2 * * * *',
        '0 0 1,15 * MON',
        '0 9-17 * * mon-fri',
        '30 2 * jan,jul sun',
        '0 0 * * 7',
        '  @daily ',
        '@HOURLY',
        '@yearly',
        '0 0 29 2 *',
        '5, * * * *',
        '60 * * * *',
        '* * *',
        '*/0 * * * *',
        '5-1 * * * *',
        'foo * * * *',
        '* * * * * *',
    ] as $expression) {
        try {
            $validated = CronSchedule::validate($expression);
        } catch (InvalidCronExpression) {
            $expressions[] = ['expression' => $expression, 'valid' => false];

            continue;
        }

        $cron = new CronSchedule($expression);
        $due = [];

        foreach ($instants as $instant) {
            $due[$instant] = $cron->isDue(CarbonImmutable::parse($instant, 'UTC'));
        }

        $between = [];

        foreach ($windows as [$after, $until]) {
            $between[$after.' .. '.$until] = $cron->isDueBetween(
                CarbonImmutable::parse($after, 'UTC'),
                CarbonImmutable::parse($until, 'UTC'),
            );
        }

        $expressions[] = [
            'expression' => $expression,
            'valid' => true,
            'validated' => $validated,
            'due' => $due,
            'due_between' => $between,
        ];
    }

    alertsContract('cron.json', alertsContractJson(['expressions' => $expressions]));
});

it('matches the wire contract fixture', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-02 08:00:00', 'UTC'));

    try {
        Health::define('disk', fn (): CheckResult => CheckResult::ok())->name('Disk space')->tags(['infra']);
        Health::define('db', fn (): CheckResult => CheckResult::failed('Connection refused'))->tags(['db']);

        $team = Team::create();

        $disk = Health::for($team)->schedule(new ScheduleHealthCheckData(
            check: 'disk',
            frequency: 'everyFiveMinutes',
            maxAttempts: 3,
            decayMinutes: 10,
            failAfter: 2,
            recoverAfter: 3,
            timeout: 30,
            tags: ['ops', 'infra'],
            notifyVia: ['mail'],
            notifyViaLevels: [3 => ['slack']],
            escalation: [1 => 'owner', 3 => 'team'],
            meta: ['service' => 'api'],
        ));
        $db = Health::for($team)->schedule(new ScheduleHealthCheckData(check: 'db', frequency: '0 * * * *'));
        HealthCheck::query()->create([
            'notifiable_type' => $team->getMorphClass(),
            'notifiable_id' => $team->getKey(),
            'health_check' => 'disk',
            'frequency' => null,
        ]);

        foreach ([[$disk, Status::Ok, 120], [$disk, Status::Ok, 80], [$disk, Status::Warning, 300], [$db, Status::Failed, 50], [$db, Status::Skipped, 10]] as [$row, $status, $duration]) {
            HealthCheckRun::query()->create([
                'health_check_id' => $row->getKey(),
                'status' => $status,
                'duration_ms' => $duration,
                'ran_at' => now()->subMinutes(10),
            ]);
        }

        Alert::query()->create([
            'notifiable_type' => $team->getMorphClass(),
            'notifiable_id' => $team->getKey(),
            'health_check_id' => $disk->getKey(),
            'status' => Status::Warning,
            'triggered_at' => now()->subHour(),
            'recovered_at' => now()->subMinutes(30),
        ]);
        Alert::query()->create([
            'notifiable_type' => $team->getMorphClass(),
            'notifiable_id' => $team->getKey(),
            'health_check_id' => $db->getKey(),
            'status' => Status::Failed,
            'message' => 'Connection refused',
            'meta' => ['exception' => 'RuntimeException', 'muted' => true],
            'triggered_at' => now()->subMinutes(5),
            'open_slot' => Alert::OPEN_SLOT,
        ]);

        Health::silences()->mute('db', reason: 'upgrade');

        Health::routes('health');
        $plain = $this->getJson('health');
        config()->set('alerts.route.details', true);
        $detailed = $this->getJson('health');
        $infra = $this->getJson('health?tag=infra');

        $long = str_repeat('x', 995).'   yyyy';
        $notification = new HealthCheckFailedNotification(
            Health::find('db')->withResult(CheckResult::failed('Connection refused')),
        );
        $mail = $notification->toMail($team);

        $disk->refresh();

        $compare = DB::connection()->getDriverName() === 'sqlite' ? alertsContract(...) : alertsContractUnordered(...);

        $compare('wire.json', alertsContractJson([
            'report' => Health::report()->toArray(),
            'report_infra_keys' => array_map(
                static fn (array $check): string => $check['key'],
                Health::report(['infra'])->toArray()['checks'],
            ),
            'status' => Health::status()->value,
            'endpoint' => [
                'plain' => ['status' => $plain->getStatusCode(), 'body' => json_decode((string) $plain->getContent(), true)],
                'details' => ['status' => $detailed->getStatusCode(), 'body' => json_decode((string) $detailed->getContent(), true)],
                'tag_infra' => ['status' => $infra->getStatusCode(), 'body' => json_decode((string) $infra->getContent(), true)],
            ],
            'scheduled_row' => [
                'health_check' => $disk->health_check,
                'frequency' => $disk->frequency,
                'max_attempts' => $disk->max_attempts,
                'decay_minutes' => $disk->decay_minutes,
                'tags' => $disk->tags,
                'meta' => $disk->meta,
                'identity_hash' => $disk->identity_hash,
            ],
            'stored_message' => [
                'long' => CheckResult::failed($long)->storedMessage(),
                'empty' => CheckResult::ok()->storedMessage(),
                'short' => CheckResult::warning('Slow')->storedMessage(),
            ],
            'notification' => [
                'array' => $notification->toArray($team),
                'via' => $notification->via($team),
                'subject' => $mail->subject,
                'lines' => $mail->introLines,
            ],
        ]));
    } finally {
        Carbon::setTestNow();
    }
});

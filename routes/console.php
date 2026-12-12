<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('tradex:notifications:market-sessions')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->when(
        fn (): bool => (bool) config(
            'tradex_notification_automation.enabled',
            false
        )
            && (bool) config(
                'tradex_notification_automation.events.market_sessions',
                true
            )
    );

Schedule::command('tradex:notifications:sweep')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->when(
        fn (): bool => (bool) config(
            'tradex_notification_automation.enabled',
            false
        )
    );

Schedule::command('tradex:notifications:economic-news')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->when(
        fn (): bool => (bool) config('tradex_notification_automation.enabled')
            && (bool) config('tradex_notification_automation.events.economic_news')
    );

Schedule::command('tradex:push:sweep')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->when(
        fn (): bool => (bool) config(
            'tradex_push.enabled',
            false
        )
            && (bool) config(
                'tradex_push.sweep.schedule_every_minute',
                true
            )
    );

Schedule::command('tradex:finance:daily-sales-report')
    ->dailyAt(
        (string) config(
            'tradex_finance.daily_report.time',
            '00:10'
        )
    )
    ->timezone(
        (string) config(
            'tradex_finance.timezone',
            'Asia/Colombo'
        )
    )
    ->withoutOverlapping(60)
    ->when(
        fn (): bool => (bool) config(
            'tradex_finance.daily_report.enabled',
            false
        )
    );

Schedule::command('tradex:copy-trade-billing:sweep')
    ->hourly()
    ->withoutOverlapping(60)
    ->when(
        fn (): bool => (bool) config(
            'tradex_copy_trading.billing.sweep_enabled',
            false
        )
    );

Schedule::command('tradex:trading-routine:sweep')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->when(
        fn (): bool => (bool) config(
            'trading_routine.enabled',
            true
        )
    );

Schedule::command('tradex:trading-floor:memberships-sweep')
    ->dailyAt((string) config('trading_floor.memberships.schedule_time', '00:15'))
    ->timezone((string) config('trading_floor.memberships.timezone', 'Asia/Colombo'))
    ->withoutOverlapping(60)
    ->when(
        fn (): bool => (bool) config('trading_floor.memberships.sweep_enabled', true)
    );

Schedule::command('tradex:trade-journal:prune')
    ->dailyAt('00:30')
    ->timezone('UTC')
    ->withoutOverlapping(60);

Schedule::command('tradex:user-activity:prune')
    ->dailyAt('00:45')
    ->timezone('UTC')
    ->withoutOverlapping(60);

Schedule::command('tradex:support:sweep')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->when(fn (): bool => (bool) config('support.sla_sweep_enabled', true));

Schedule::command('tradex:security:incidents')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('tradex:security:alerts')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('tradex:security:operations')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

Schedule::command('tradex:support:daily-summary')
    ->dailyAt((string) config('support.daily_summary_time', '08:30'))
    ->timezone((string) config('support.timezone', 'Asia/Colombo'))
    ->withoutOverlapping(30)
    ->when(fn (): bool => (bool) config('support.daily_summary_enabled', false));

Schedule::command('tradex:trading-floor:reminders')
    ->dailyAt((string) config('trading_floor.reminders.schedule_time', '08:00'))
    ->timezone((string) config('trading_floor.reminders.timezone', 'Asia/Colombo'))
    ->withoutOverlapping(60)
    ->when(
        fn (): bool => (bool) config(
            'trading_floor.reminders.automation_enabled',
            false
        )
    );

$economicNewsSyncMinutes = max(
    1,
    min(30, (int) config('economic_news.sync.frequency_minutes', 5))
);

Schedule::command('tradex:economic-news:sync')
    ->cron(sprintf('*/%d * * * *', $economicNewsSyncMinutes))
    ->withoutOverlapping(max(5, $economicNewsSyncMinutes + 2))
    ->when(
        fn (): bool => (bool) config(
            'economic_news.sync.enabled',
            false
        )
    );

Schedule::command('tradex:instruments:sync --group=cse')
    ->everyFifteenMinutes()
    ->weekdays()
    ->timezone('Asia/Colombo')
    ->when(fn (): bool => now('Asia/Colombo')->format('H:i') >= '09:30'
        && now('Asia/Colombo')->format('H:i') < '14:30')
    ->withoutOverlapping(15);

Schedule::command('tradex:instruments:sync --group=india')
    ->everyFifteenMinutes()
    ->weekdays()
    ->timezone('Asia/Kolkata')
    ->when(fn (): bool => now('Asia/Kolkata')->format('H:i') >= '09:15'
        && now('Asia/Kolkata')->format('H:i') < '15:30')
    ->withoutOverlapping(15);

Schedule::command('tradex:instruments:sync --group=us')
    ->everyFifteenMinutes()
    ->weekdays()
    ->timezone('America/New_York')
    ->when(fn (): bool => now('America/New_York')->format('H:i') >= '09:30'
        && now('America/New_York')->format('H:i') < '16:00')
    ->withoutOverlapping(15);

// IC Markets server time is New York time plus seven hours.
foreach (['forex' => '17:01', 'indices-commodities' => '18:00'] as $group => $reopen) {
    Schedule::command('tradex:instruments:sync --group='.$group)
        ->everyFifteenMinutes()
        ->when(function () use ($reopen): bool {
            $now = now('America/New_York');
            $time = $now->format('H:i');

            return match ($now->dayOfWeekIso) {
                5 => $time < '16:57',
                6 => false,
                7 => $time >= $reopen,
                default => true,
            };
        })
        ->withoutOverlapping(15);
}

Schedule::command('tradex:instruments:sync --group=continuous')
    ->everyFifteenMinutes()
    ->withoutOverlapping(15);

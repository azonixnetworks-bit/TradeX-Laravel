<?php

namespace App\Console\Commands;

use App\Models\EconomicEvent;
use App\Models\NotificationMessage;
use App\Services\Notifications\Automation\NotificationAutomationPublisher;
use App\Services\Push\TradeAlertPushEvents;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class EconomicNewsNotificationCommand extends Command
{
    protected $signature = 'tradex:notifications:economic-news';

    protected $description = 'Publish recent economic news and high-impact No Trade Zone alerts.';

    public function handle(NotificationAutomationPublisher $publisher): int
    {
        if (! config('tradex_notification_automation.enabled')
            || ! config('tradex_notification_automation.events.economic_news')) {
            return self::SUCCESS;
        }

        $now = CarbonImmutable::now('UTC');
        $lookback = $now->subMinutes(5);
        $nextZone = $now->addMinutes(30);

        $events = EconomicEvent::query()
            ->where('is_published', true)
            ->with('activeOverride')
            ->where(function ($query) use ($lookback, $now, $nextZone): void {
                $query->whereBetween('released_at', [$lookback, $now])
                    ->orWhereBetween('scheduled_at_utc', [
                        $lookback->addMinutes(30),
                        $nextZone,
                    ]);
            });

        foreach ($events->lazyById() as $event) {
            $effective = $event->effectiveIntelligence();
            if ($effective['status'] === EconomicEvent::STATUS_CANCELLED) {
                continue;
            }

            $released = $event->released_at;
            if ($released !== null && $released->betweenIncluded($lookback, $now)
                && in_array($effective['status'], [
                    EconomicEvent::STATUS_RELEASED,
                    EconomicEvent::STATUS_REVISED,
                ], true)) {
                $this->publish(
                    $publisher,
                    $event,
                    TradeAlertPushEvents::ECONOMIC_NEWS_PUBLISHED,
                    NotificationMessage::PRIORITY_NORMAL,
                    $now->addHour(),
                );
            }

            $scheduled = $event->scheduled_at_utc;
            if ($effective['impact'] === EconomicEvent::IMPACT_HIGH
                && $scheduled !== null
                && $scheduled->betweenIncluded($lookback->addMinutes(30), $nextZone)
                && $released === null) {
                $this->publish(
                    $publisher,
                    $event,
                    TradeAlertPushEvents::NO_TRADE_ZONE_STARTED,
                    NotificationMessage::PRIORITY_HIGH,
                    $scheduled->toImmutable()->addMinutes(30),
                );
            }
        }

        return self::SUCCESS;
    }

    private function publish(
        NotificationAutomationPublisher $publisher,
        EconomicEvent $event,
        string $type,
        string $priority,
        CarbonImmutable $expiresAt
    ): void {
        $noTradeZone = $type === TradeAlertPushEvents::NO_TRADE_ZONE_STARTED;
        $publisher->publish(
            eventKey: strtolower($type).':'.$event->uuid,
            eventType: $type,
            payload: [
                'audience' => NotificationMessage::AUDIENCE_ALL,
                'category' => NotificationMessage::CATEGORY_SYSTEM,
                'priority' => $priority,
                'title' => TradeAlertPushEvents::TITLES[$type],
                'body' => $noTradeZone
                    ? 'The No Trade Zone has started for '.$event->title.'.'
                    : 'Economic news released: '.$event->title.'.',
                'action_type' => NotificationMessage::ACTION_DASHBOARD,
                'expires_at' => $expiresAt->toIso8601String(),
            ],
            sourceType: 'ECONOMIC_EVENT',
            sourceReference: $event->uuid,
        );
    }
}

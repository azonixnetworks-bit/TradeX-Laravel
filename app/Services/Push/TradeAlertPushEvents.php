<?php

namespace App\Services\Push;

use App\Models\NotificationAutomationEvent;
use App\Models\NotificationMessage;

final class TradeAlertPushEvents
{
    public const ECONOMIC_NEWS_PUBLISHED = 'ECONOMIC_NEWS_PUBLISHED';

    public const NO_TRADE_ZONE_STARTED = 'NO_TRADE_ZONE_STARTED';

    public const TITLES = [
        'TRADE_IDEA_PUBLISHED' => 'New Trade Idea',
        'DAILY_TRADE_IDEA_PUBLISHED' => 'New Trade Idea',
        self::ECONOMIC_NEWS_PUBLISHED => 'Economic News',
        self::NO_TRADE_ZONE_STARTED => 'No Trade Zone Alert',
        'AFFILIATE_REFERRAL_JOINED' => 'New Affiliate Referral',
    ];

    public static function typeFor(NotificationMessage $message): ?string
    {
        return NotificationAutomationEvent::query()
            ->where('notification_message_id', $message->getKey())
            ->whereIn('event_type', array_keys(self::TITLES))
            ->value('event_type');
    }
}

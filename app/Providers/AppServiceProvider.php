<?php

namespace App\Providers;

use App\Models\AuditLog;
use App\Models\PersonalAccessToken;
use App\Services\Security\LoginCountryMonitor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        AuditLog::created(function (AuditLog $audit): void {
            try {
                app(LoginCountryMonitor::class)->observe($audit);
            } catch (\Throwable) {
                // GeoIP enrichment must never interrupt authentication.
            }
        });

        Sanctum::usePersonalAccessTokenModel(
            PersonalAccessToken::class
        );

        RateLimiter::for(
            'api-login',
            function (
                Request $request
            ): array {
                $email = Str::lower(
                    trim(
                        (string) $request
                            ->input(
                                'email',
                                'unknown'
                            )
                    )
                );

                return [
                    Limit::perMinute(
                        (int) config(
                            'tradex_auth.rate_limits.login_per_minute',
                            5
                        )
                    )->by(
                        $email
                        .'|'
                        .$request->ip()
                    ),

                    Limit::perHour(
                        (int) config(
                            'tradex_auth.rate_limits.login_per_hour_ip',
                            30
                        )
                    )->by(
                        'ip|'
                        .$request->ip()
                    ),
                ];
            }
        );

        RateLimiter::for(
            'api-refresh',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_auth.rate_limits.refresh_per_minute',
                    30
                )
            )->by(
                $request->ip()
            )
        );

        RateLimiter::for(
            'api-share-card',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_auth.rate_limits.share_card_per_minute',
                    30
                )
            )->by(
                (string) (
                    $request->user()
                        ?->getAuthIdentifier()
                    ?? $request->ip()
                )
            )
        );

        RateLimiter::for(
            'api-register-start',
            function (
                Request $request
            ): array {
                $email = Str::lower(
                    trim(
                        (string) $request
                            ->input(
                                'email',
                                'unknown'
                            )
                    )
                );

                return [
                    Limit::perMinute(
                        (int) config(
                            'tradex_registration.rate_limits.start_per_minute',
                            3
                        )
                    )->by(
                        $email
                        .'|'
                        .$request->ip()
                    ),

                    Limit::perHour(
                        (int) config(
                            'tradex_registration.rate_limits.start_per_hour_ip',
                            20
                        )
                    )->by(
                        'register-ip|'
                        .$request->ip()
                    ),
                ];
            }
        );

        RateLimiter::for(
            'api-register-otp-send',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_registration.rate_limits.otp_send_per_minute',
                    3
                )
            )->by(
                (string) $request->input(
                    'registration_id',
                    $request->ip()
                )
                .'|'
                .$request->ip()
            )
        );

        RateLimiter::for(
            'api-register-verify',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_registration.rate_limits.verify_per_minute',
                    10
                )
            )->by(
                (string) $request->input(
                    'registration_id',
                    $request->ip()
                )
                .'|'
                .$request->ip()
            )
        );

        RateLimiter::for(
            'api-register-totp',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_registration.rate_limits.totp_per_minute',
                    10
                )
            )->by(
                (string) $request->input(
                    'registration_id',
                    $request->ip()
                )
                .'|'
                .$request->ip()
            )
        );

        RateLimiter::for(
            'api-profile-read',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_profile.rate_limits.read_per_minute',
                    60
                )
            )->by(
                (string) (
                    $request->user()
                        ?->getAuthIdentifier()
                    ?? $request->ip()
                )
            )
        );

        RateLimiter::for(
            'api-profile-write',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_profile.rate_limits.write_per_minute',
                    20
                )
            )->by(
                (string) (
                    $request->user()
                        ?->getAuthIdentifier()
                    ?? $request->ip()
                )
            )
        );

        RateLimiter::for(
            'api-profile-sensitive',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_profile.rate_limits.sensitive_per_minute',
                    10
                )
            )->by(
                (string) (
                    $request->user()
                        ?->getAuthIdentifier()
                    ?? $request->ip()
                )
            )
        );

        RateLimiter::for(
            'api-profile-contact',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_profile.rate_limits.contact_per_minute',
                    8
                )
            )->by(
                (string) (
                    $request->user()
                        ?->getAuthIdentifier()
                    ?? $request->ip()
                )
            )
        );

        RateLimiter::for(
            'api-education-read',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_education.rate_limits.read_per_minute',
                    120
                )
            )->by(
                (string) (
                    $request->user()
                        ?->getAuthIdentifier()
                    ?? $request->ip()
                )
            )
        );

        RateLimiter::for(
            'api-education-progress',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_education.rate_limits.progress_per_minute',
                    30
                )
            )->by(
                (string) (
                    $request->user()
                        ?->getAuthIdentifier()
                    ?? $request->ip()
                )
            )
        );

        RateLimiter::for(
            'api-education-token',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_education.rate_limits.token_per_minute',
                    20
                )
            )->by(
                (string) (
                    $request->user()
                        ?->getAuthIdentifier()
                    ?? $request->ip()
                )
            )
        );

        RateLimiter::for(
            'api-education-playback',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_education.rate_limits.playback_asset_per_minute',
                    600
                )
            )->by(
                hash(
                    'sha256',
                    (string) $request->route(
                        'token',
                        $request->ip()
                    )
                )
            )
        );

        RateLimiter::for(
            'api-education-assignment-action',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_education.rate_limits.assignment_action_per_minute',
                    20
                )
            )->by(
                (string) (
                    $request->user()
                        ?->getAuthIdentifier()
                    ?? $request->ip()
                )
            )
        );

        RateLimiter::for(
            'api-education-assignment-material',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_education.rate_limits.assignment_material_per_minute',
                    30
                )
            )->by(
                (string) (
                    $request->user()
                        ?->getAuthIdentifier()
                    ?? $request->ip()
                )
            )
        );

        RateLimiter::for(
            'api-education-ai',
            fn (Request $request): Limit => Limit::perMinute(
                (int) config('tradex_education.rate_limits.ai_per_minute', 20)
            )->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()))
        );

        RateLimiter::for(
            'api-trade-ideas-read',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_trade_ideas_api.rate_limits.read_per_minute',
                    120
                )
            )->by(
                (string) (
                    $request->user()
                        ?->getAuthIdentifier()
                    ?? $request->ip()
                )
            )
        );

        RateLimiter::for(
            'api-trade-ideas-media',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_trade_ideas_api.rate_limits.media_per_minute',
                    60
                )
            )->by(
                (string) (
                    $request->user()
                        ?->getAuthIdentifier()
                    ?? $request->ip()
                )
            )
        );

        RateLimiter::for(
            'api-trade-ideas-share',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_trade_ideas_api.rate_limits.share_per_minute',
                    20
                )
            )->by(
                (string) (
                    $request->user()
                        ?->getAuthIdentifier()
                    ?? $request->ip()
                )
            )
        );

        RateLimiter::for(
            'api-our-channel-read',
            fn (
                Request $request
            ): Limit => Limit::perMinute(
                (int) config(
                    'tradex_our_channel_api.rate_limits.read_per_minute',
                    120
                )
            )->by(
                (string) (
                    $request->user()
                        ?->getAuthIdentifier()
                    ?? $request->ip()
                )
            )
        );

        $supportKey = fn (Request $request): string => 'support|'.($request->user()?->getAuthIdentifier() ?? $request->ip());
        RateLimiter::for('api-support-read', fn (Request $request): Limit => Limit::perMinute(120)->by($supportKey($request)));
        RateLimiter::for('api-support-write', fn (Request $request): Limit => Limit::perMinute(20)->by($supportKey($request)));
        RateLimiter::for('api-support-message', fn (Request $request): Limit => Limit::perMinute(30)->by($supportKey($request)));
        RateLimiter::for('api-support-upload', fn (Request $request): Limit => Limit::perMinute(10)->by($supportKey($request)));
        RateLimiter::for('api-support-download', fn (Request $request): Limit => Limit::perMinute(60)->by($supportKey($request)));
        RateLimiter::for('api-support-chat-start', fn (Request $request): Limit => Limit::perHour(5)->by($supportKey($request)));
        RateLimiter::for('api-support-heartbeat', fn (Request $request): Limit => Limit::perMinute(30)->by($supportKey($request)));
    }
}

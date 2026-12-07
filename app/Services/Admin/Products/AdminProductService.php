<?php

namespace App\Services\Admin\Products;

use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminProductService
{
    public function create(
        AdminUser $admin,
        array $data,
        Request $request
    ): Product {
        return DB::transaction(
            function () use (
                $admin,
                $data,
                $request
            ): Product {
                $product = Product::query()->create([
                    'code' => strtoupper(
                        trim((string) $data['code'])
                    ),
                    'name' => trim(
                        (string) $data['name']
                    ),
                    'description' => filled(
                        $data['description'] ?? null
                    )
                        ? trim(
                            (string) $data['description']
                        )
                        : null,
                    'billing_type' => strtoupper(
                        trim((string) $data['billing_type'])
                    ),
                    'currency' => strtoupper(
                        trim((string) $data['currency'])
                    ),
                    'amount_minor' =>
                        (int) $data['amount_minor'],
                    'referral_discount_percent' =>
                        (int) ($data['referral_discount_percent'] ?? 30),
                    'is_active' =>
                        (bool) $data['is_active'],
                    'created_by_admin_id' =>
                        $admin->getKey(),
                    'updated_by_admin_id' =>
                        $admin->getKey(),
                ]);

                AuditLog::record(
                    actorType: 'ADMIN',
                    actorId: $admin->getKey(),
                    action:
                        'PRODUCT_CATALOG_CREATED',
                    module:
                        'PRODUCTS',
                    targetType:
                        'PRODUCT',
                    targetId:
                        $product->getKey(),
                    oldValues: null,
                    newValues: [
                        'product_code' =>
                            $product->code,
                        'name' =>
                            $product->name,
                        'description' =>
                            $product->description,
                        'billing_type' =>
                            $product->billing_type,
                        'currency' =>
                            $product->currency,
                        'amount_minor' =>
                            (int) $product->amount_minor,
                        'referral_discount_percent' =>
                            (int) $product->referral_discount_percent,
                        'is_active' =>
                            (bool) $product->is_active,
                    ],
                    ipAddress:
                        $request->ip(),
                    userAgent:
                        $request->userAgent()
                );

                return $product->fresh();
            },
            3
        );
    }

    public function update(
        Product $product,
        AdminUser $admin,
        array $data,
        Request $request
    ): Product {
        return DB::transaction(
            function () use (
                $product,
                $admin,
                $data,
                $request
            ): Product {
                $locked = Product::query()
                    ->whereKey(
                        $product->getKey()
                    )
                    ->lockForUpdate()
                    ->firstOrFail();

                $before = [
                    'name' =>
                        $locked->name,
                    'description' =>
                        $locked->description,
                    'amount_minor' =>
                        (int) $locked
                            ->amount_minor,
                    'referral_discount_percent' =>
                        (int) $locked
                            ->referral_discount_percent,
                    'is_active' =>
                        (bool) $locked
                            ->is_active,
                ];

                if ($locked->isEducationPremium() && array_key_exists('coupon_input_visible', $data)) {
                    $before += $locked->only(['coupon_input_visible', 'checkout_coupon_code', 'coupon_price_lkr_minor', 'coupon_discount_percent', 'coupon_usd_rate_lkr_minor', 'coupon_usdt_rate_lkr_minor']);
                    $locked->forceFill([
                        'coupon_input_visible' => (bool) $data['coupon_input_visible'],
                        'checkout_coupon_code' => strtoupper((string) ($data['checkout_coupon_code'] ?? '')) ?: null,
                        'coupon_price_lkr_minor' => isset($data['coupon_price_lkr'])
                            ? (int) round((float) $data['coupon_price_lkr'] * 100)
                            : null,
                        'coupon_discount_percent' => $data['coupon_discount_percent'] ?? null,
                        'coupon_usd_rate_lkr_minor' => isset($data['coupon_usd_rate_lkr'])
                            ? (int) round((float) $data['coupon_usd_rate_lkr'] * 100)
                            : null,
                        'coupon_usdt_rate_lkr_minor' => isset($data['coupon_usdt_rate_lkr'])
                            ? (int) round((float) $data['coupon_usdt_rate_lkr'] * 100)
                            : null,
                    ]);
                }

                $locked->forceFill([
                    'name' =>
                        trim(
                            (string) $data[
                                'name'
                            ]
                        ),
                    'description' =>
                        filled(
                            $data[
                                'description'
                            ] ?? null
                        )
                            ? trim(
                                (string) $data[
                                    'description'
                                ]
                            )
                            : null,
                    'amount_minor' =>
                        (int) $data[
                            'amount_minor'
                        ],
                    'referral_discount_percent' =>
                        (int) ($data['referral_discount_percent']
                            ?? $locked->referral_discount_percent),
                    'is_active' =>
                        (bool) $data[
                            'is_active'
                        ],
                    'updated_by_admin_id' =>
                        $admin->getKey(),
                ])->save();

                $after = [
                    'name' =>
                        $locked->name,
                    'description' =>
                        $locked->description,
                    'amount_minor' =>
                        (int) $locked
                            ->amount_minor,
                    'referral_discount_percent' =>
                        (int) $locked
                            ->referral_discount_percent,
                    'is_active' =>
                        (bool) $locked
                            ->is_active,
                ];

                if (array_key_exists('coupon_input_visible', $before)) {
                    $after += $locked->only(['coupon_input_visible', 'checkout_coupon_code', 'coupon_price_lkr_minor', 'coupon_discount_percent', 'coupon_usd_rate_lkr_minor', 'coupon_usdt_rate_lkr_minor']);
                    unset($before['checkout_coupon_code'], $after['checkout_coupon_code']);
                }

                AuditLog::record(
                    actorType: 'ADMIN',
                    actorId: $admin->getKey(),
                    action:
                        'PRODUCT_CATALOG_UPDATED',
                    module:
                        'PRODUCTS',
                    targetType:
                        'PRODUCT',
                    targetId:
                        $locked->getKey(),
                    oldValues:
                        $before,
                    newValues: [
                        ...$after,
                        'product_code' =>
                            $locked->code,
                        'billing_type' =>
                            $locked
                                ->billing_type,
                        'currency' =>
                            $locked->currency,
                    ],
                    ipAddress:
                        $request->ip(),
                    userAgent:
                        $request->userAgent()
                );

                return $locked->fresh();
            },
            3
        );
    }
}

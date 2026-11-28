<?php

namespace App\Http\Requests\Admin\TradeIdeas;

use App\Models\AdminUser;
use App\Models\TradeIdea;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePublicTradeResultRequest extends FormRequest
{
    public function authorize(): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof AdminUser
            && $admin->hasPermission('trade_ideas.close');
    }

    public function rules(): array
    {
        return [
            'show_on_website' => ['required', 'boolean'],
            'after_chart_image' => [
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:10240',
            ],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'show_on_website' => $this->boolean('show_on_website'),
        ]);
    }

    public function after(): array
    {
        return [function ($validator): void {
            $tradeIdea = $this->route('tradeIdea');

            if (! $tradeIdea instanceof TradeIdea || ! $tradeIdea->isClosed()) {
                $validator->errors()->add('show_on_website', 'Only a closed Trade Idea result can be updated.');
                return;
            }

            if (! $this->boolean('show_on_website')) {
                return;
            }

            if (! $tradeIdea->hasChartImage()) {
                $validator->errors()->add('show_on_website', 'A Before chart image is required.');
            }

            if (! $this->hasFile('after_chart_image') && ! $tradeIdea->hasAfterChartImage()) {
                $validator->errors()->add('after_chart_image', 'An After chart image is required for website publication.');
            }

            if (! in_array($tradeIdea->close_outcome, [
                TradeIdea::OUTCOME_WIN,
                TradeIdea::OUTCOME_LOSS,
                TradeIdea::OUTCOME_BREAKEVEN,
            ], true)) {
                $validator->errors()->add('show_on_website', 'Only WIN, LOSS or BREAKEVEN results can be published.');
            }
        }];
    }
}

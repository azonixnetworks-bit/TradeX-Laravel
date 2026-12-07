{{-- TradeX Admin — ADMIN-05 REV3 Trade Idea Detail --}}

@extends('admin.layouts.app')

@section('title', $tradeIdea->symbol . ' Trade Idea | TradeX')
@section('page-title', 'Trade Ideas')

@push('styles')
<style>
    .ti-layout{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(300px,.75fr);gap:20px}.ti-panel{padding:21px}.ti-hero{display:flex;justify-content:space-between;gap:18px;align-items:flex-start;margin-bottom:18px}.ti-hero h2{margin:5px 0;font-size:20px}.ti-hero p{margin:0;font-size:11px;opacity:.58;line-height:1.6}.ti-badges{display:flex;gap:7px;flex-wrap:wrap;justify-content:flex-end}
    .ti-badge{padding:6px 9px;border-radius:999px;border:1px solid rgba(255,255,255,.08);font-size:9px;font-weight:800}.ti-badge.buy{color:#77d9a6;border-color:rgba(119,217,166,.22)}.ti-badge.sell{color:#ff8585;border-color:rgba(255,133,133,.22)}
    .structure-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:9px}.metric{padding:12px;border:1px solid rgba(255,255,255,.06);border-radius:10px;background:rgba(255,255,255,.018)}.metric span{display:block;font-size:8px;opacity:.45;text-transform:uppercase;margin-bottom:4px}.metric strong{font-size:11px;word-break:break-word}
    .section-title{margin:22px 0 10px;font-size:12px;letter-spacing:.04em}.target-list{display:grid;gap:8px}.target{display:flex;justify-content:space-between;gap:12px;padding:11px 12px;border:1px solid rgba(255,255,255,.06);border-radius:10px}.target.hit{border-color:rgba(119,217,166,.22);background:rgba(119,217,166,.04)}.target span{font-size:10px;opacity:.55}.target strong{font-size:11px}.analysis{white-space:pre-wrap;font-size:11px;line-height:1.7;opacity:.7}
    .timeline{display:grid;gap:9px}.timeline-item{padding:12px;border-left:2px solid rgba(218,178,88,.4);background:rgba(255,255,255,.018);border-radius:0 9px 9px 0}.timeline-item strong{font-size:10px}.timeline-item p{margin:5px 0 0;font-size:10px;opacity:.62;line-height:1.55}.timeline-item small{display:block;margin-top:6px;font-size:8px;opacity:.4}
    .action-box{padding:16px;border:1px solid rgba(255,255,255,.07);border-radius:12px;margin-bottom:12px}.action-box h3{margin:0 0 6px;font-size:12px}.action-box p{margin:0 0 12px;font-size:9px;opacity:.5;line-height:1.55}.action-box input,.action-box textarea,.action-box select{width:100%;box-sizing:border-box;margin-bottom:8px;padding:9px 10px;border:1px solid rgba(255,255,255,.08);border-radius:9px;background:rgba(255,255,255,.025);color:inherit;font:inherit;font-size:10px}.action-box textarea{min-height:75px;resize:vertical}.action-box button,.action-link{display:block;width:100%;box-sizing:border-box;padding:9px 10px;border-radius:9px;text-align:center;text-decoration:none;font:inherit;font-size:10px;font-weight:800;cursor:pointer}
    .publish{border:1px solid rgba(218,178,88,.25);background:rgba(218,178,88,.09);color:#e0ba65}.update{border:1px solid rgba(119,217,166,.2);background:rgba(119,217,166,.05);color:#77d9a6}.close{border:1px solid rgba(255,179,71,.22);background:rgba(255,179,71,.06);color:#ffc173}.delete{border:1px solid rgba(255,91,91,.24);background:rgba(255,91,91,.06);color:#ff8585}.action-link{border:1px solid rgba(255,255,255,.09);background:rgba(255,255,255,.035);color:inherit;margin-bottom:8px}
    .integrity-note{padding:12px;border:1px solid rgba(218,178,88,.14);border-radius:10px;background:rgba(218,178,88,.035);font-size:9px;line-height:1.6;opacity:.72}.optional-empty{padding:12px;border:1px dashed rgba(255,255,255,.08);border-radius:10px;font-size:10px;opacity:.5}
    @media(max-width:980px){.ti-layout{grid-template-columns:1fr}.structure-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media(max-width:580px){.ti-hero{flex-direction:column}.ti-badges{justify-content:flex-start}.structure-grid{grid-template-columns:1fr}}
</style>
@endpush

@section('content')
<div class="page-header">
    <div>
        <div class="page-eyebrow">ADMIN-05 REV3 · TRADE IDEA LIFECYCLE</div>
        <h1>{{ $tradeIdea->symbol }} <span>{{ $tradeIdea->direction }}</span></h1>
        <p>{{ $tradeIdea->title }}</p>
    </div>

    <div>
        <a
            class="secondary-btn"
            href="{{ route('admin.trade_ideas.index') }}"
        >
            ← Back to Trade Ideas
        </a>
    </div>
</div>

<div class="ti-layout">
    <div>
        <section class="panel ti-panel">
            <div class="ti-hero">
                <div>
                    <div class="panel-eyebrow">
                        {{ $tradeIdea->category }}

                        @if($tradeIdea->market_region)
                            · {{ str_replace('_',' ',$tradeIdea->market_region) }}
                        @endif
                    </div>

                    <h2>{{ $tradeIdea->title }}</h2>

                    <p>
                        {{ $tradeIdea->summary ?: 'No optional summary added.' }}
                    </p>
                </div>

                <div class="ti-badges">
                    <span class="ti-badge {{ strtolower($tradeIdea->direction) }}">
                        {{ $tradeIdea->direction }}
                    </span>

                    <span class="ti-badge">
                        {{ $tradeIdea->timeframe }}
                    </span>

                    <span class="ti-badge">
                        {{ $tradeIdea->status }}
                    </span>
                </div>
            </div>

            @if(
                $tradeIdea->hasChartImage()
                || $tradeIdea->tradingview_url
            )
                <h3 class="section-title">
                    CHART / TRADINGVIEW · OPTIONAL
                </h3>

                @if($tradeIdea->hasChartImage())
                    <img
                        src="{{ route('admin.trade_ideas.chart_image', ['tradeIdea'=>$tradeIdea]) }}"
                        alt="Trade Idea chart"
                        style="display:block;width:100%;max-height:620px;object-fit:contain;border-radius:12px;border:1px solid rgba(255,255,255,.07);background:#080808"
                    >
                @endif

                @if($tradeIdea->tradingview_url)
                    <a
                        href="{{ $tradeIdea->tradingview_url }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="action-link"
                        style="margin-top:10px"
                    >
                        Open TradingView Chart ↗
                    </a>
                @endif
            @endif

            <h3 class="section-title">
                TRADE STRUCTURE · OPTIONAL
            </h3>

            @if(
                $tradeIdea->entry_price_low !== null
                || $tradeIdea->entry_price_high !== null
                || $tradeIdea->stop_loss !== null
                || $tradeIdea->targets->isNotEmpty()
                || $tradeIdea->entry_price_actual !== null
                || $tradeIdea->current_stop_loss !== null
            )
                <div class="structure-grid">
                    <div class="metric">
                        <span>Entry Zone</span>
                        <strong>{{ $tradeIdea->displayEntryZone() }}</strong>
                    </div>

                    <div class="metric">
                        <span>Initial Stop Loss</span>
                        <strong>{{ $tradeIdea->stop_loss ?? '—' }}</strong>
                    </div>

                    <div class="metric">
                        <span>Current Stop Loss</span>
                        <strong>{{ $tradeIdea->current_stop_loss ?? '—' }}</strong>
                    </div>

                    <div class="metric">
                        <span>Actual Entry</span>
                        <strong>{{ $tradeIdea->entry_price_actual ?? '—' }}</strong>
                    </div>
                </div>

                @if($tradeIdea->targets->isNotEmpty())
                    <div class="target-list" style="margin-top:10px">
                        @foreach($tradeIdea->targets as $target)
                            <div class="target {{ $target->isHit() ? 'hit' : '' }}">
                                <div>
                                    <strong>{{ $target->label }}</strong>
                                    <span>{{ $target->isHit() ? ' · HIT' : ' · OPEN' }}</span>
                                </div>

                                <div>
                                    <strong>{{ $target->price }}</strong>

                                    @if($target->isHit())
                                        <span> @ {{ $target->hit_price }}</span>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            @else
                <div class="optional-empty">
                    No optional Trade Structure was supplied for this idea.
                </div>
            @endif

            <h3 class="section-title">
                CONTEXT · OPTIONAL
            </h3>

            @if($tradeIdea->analysis)
                <div class="analysis">
                    {{ $tradeIdea->analysis }}
                </div>
            @else
                <div class="optional-empty">
                    No optional analysis / rationale was supplied.
                </div>
            @endif

            @if($tradeIdea->isClosed())
                <h3 class="section-title">
                    CLOSE RESULT
                </h3>

                <div class="structure-grid">
                    <div class="metric">
                        <span>Outcome</span>
                        <strong>{{ $tradeIdea->close_outcome }}</strong>
                    </div>

                    <div class="metric">
                        <span>Close Price</span>
                        <strong>{{ $tradeIdea->close_price ?? '—' }}</strong>
                    </div>

                    <div class="metric">
                        <span>Closed At</span>
                        <strong>{{ $tradeIdea->closed_at?->format('Y-m-d H:i') }}</strong>
                    </div>
                </div>

                <div
                    class="analysis"
                    style="margin-top:12px"
                >
                    {{ $tradeIdea->close_note }}
                </div>

                <div class="integrity-note" style="margin-top:12px">
                    Public website:
                    <strong>{{ $tradeIdea->isPublicWebsiteResult() ? 'VISIBLE' : 'NOT VISIBLE' }}</strong>
                </div>
            @endif
        </section>

        <section
            class="panel ti-panel"
            style="margin-top:20px"
        >
            <div class="panel-eyebrow">
                IMMUTABLE HISTORY
            </div>

            <h2
                style="margin:5px 0 15px;font-size:16px"
            >
                Timeline
            </h2>

            <div class="timeline">
                @forelse($tradeIdea->updates as $update)
                    <div class="timeline-item">
                        <strong>
                            {{ str_replace('_', ' ', $update->type) }}
                        </strong>

                        <p>
                            {{ $update->message ?: 'No timeline note.' }}
                        </p>

                        <small>
                            {{ $update->created_at?->format('Y-m-d H:i:s') }}

                            @if($update->createdByAdmin)
                                · {{ $update->createdByAdmin->name }}
                            @endif
                        </small>
                    </div>
                @empty
                    <div class="integrity-note">
                        No post-publication timeline updates yet.
                    </div>
                @endforelse
            </div>
        </section>
    </div>

    <aside>
        @if($tradeIdea->isDraft())
            @if($permissions['update'] ?? false)
                <a
                    class="action-link"
                    href="{{ route('admin.trade_ideas.edit', ['tradeIdea'=>$tradeIdea]) }}"
                >
                    Edit Draft Setup
                </a>
            @endif

            @if($permissions['publish'] ?? false)
                <div class="action-box">
                    <h3>Publish Trade Idea</h3>

                    <p>
                        Optional structure/context may be empty.
                        Publishing locks the current idea record.
                    </p>

                    <form
                        method="POST"
                        action="{{ route('admin.trade_ideas.publication', ['tradeIdea'=>$tradeIdea]) }}"
                        onsubmit="return confirm('Publish and lock this Trade Idea?');"
                    >
                        @csrf
                        @method('PATCH')

                        <textarea
                            name="reason"
                            maxlength="1000"
                            placeholder="Optional audit reason"
                        ></textarea>

                        <button
                            class="publish"
                            type="submit"
                        >
                            Publish & Lock
                        </button>
                    </form>
                </div>
            @endif

            @if($permissions['delete'] ?? false)
                <div class="action-box">
                    <h3>Delete Draft</h3>
                    <p>Only unpublished drafts can be deleted.</p>

                    <form
                        method="POST"
                        action="{{ route('admin.trade_ideas.destroy', ['tradeIdea'=>$tradeIdea]) }}"
                        onsubmit="return confirm('Delete this draft Trade Idea?');"
                    >
                        @csrf
                        @method('DELETE')

                        <button
                            class="delete"
                            type="submit"
                        >
                            Delete Draft
                        </button>
                    </form>
                </div>
            @endif
        @endif

        @if(
            $tradeIdea->isPublished()
            && ($permissions['update'] ?? false)
        )
            <div class="action-box">
                <h3>Add Timeline Update</h3>

                <p>
                    Live-state updates remain audited after publication.
                </p>

                <form
                    method="POST"
                    action="{{ route('admin.trade_ideas.updates.store', ['tradeIdea'=>$tradeIdea]) }}"
                >
                    @csrf

                    <select
                        name="type"
                        required
                    >
                        <option value="NOTE">Note</option>
                        <option value="ENTRY_TRIGGERED">Entry Triggered</option>
                        <option value="STOP_MOVED">Stop Moved</option>

                        @if($tradeIdea->targets->whereNull('hit_at')->isNotEmpty())
                            <option value="TARGET_HIT">Target Hit</option>
                        @endif
                    </select>

                    <input
                        name="price"
                        inputmode="decimal"
                        placeholder="Price for Entry / Stop"
                    >

                    @if($tradeIdea->targets->whereNull('hit_at')->isNotEmpty())
                        <select name="target_id">
                            <option value="">Select target when Target Hit</option>

                            @foreach($tradeIdea->targets->whereNull('hit_at') as $target)
                                <option value="{{ $target->id }}">
                                    {{ $target->label }} · {{ $target->price }}
                                </option>
                            @endforeach
                        </select>
                    @endif

                    <textarea
                        name="message"
                        maxlength="5000"
                        placeholder="Timeline note"
                    ></textarea>

                    <button
                        class="update"
                        type="submit"
                    >
                        Add Audited Update
                    </button>
                </form>
            </div>
        @endif

        @if(
            $tradeIdea->isClosed()
            && ($permissions['close'] ?? false)
        )
            <div class="action-box">
                <h3>Completed Result Website</h3>
                <p>Upload or replace the After chart and control public website visibility.</p>

                @if($tradeIdea->hasAfterChartImage())
                    <a
                        class="action-link"
                        href="{{ route('admin.trade_ideas.after_chart_image', ['tradeIdea'=>$tradeIdea]) }}"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        View Current After Image ↗
                    </a>
                @endif

                <form
                    method="POST"
                    enctype="multipart/form-data"
                    action="{{ route('admin.trade_ideas.public_result', ['tradeIdea'=>$tradeIdea]) }}"
                    style="margin-top:12px"
                >
                    @csrf
                    @method('PATCH')

                    <input type="hidden" name="show_on_website" value="0">

                    <label style="display:block;margin-bottom:6px;font-weight:700">
                        After chart image
                    </label>
                    <input
                        type="file"
                        name="after_chart_image"
                        accept="image/jpeg,image/png,image/webp"
                    >
                    @error('after_chart_image')<small>{{ $message }}</small>@enderror

                    <label style="display:flex;gap:9px;align-items:flex-start;margin:14px 0">
                        <input
                            type="checkbox"
                            name="show_on_website"
                            value="1"
                            style="width:auto;margin-top:3px"
                            @checked($tradeIdea->show_on_website)
                        >
                        <span>
                            <strong>Show completed result on public website</strong><br>
                            <small>Requires Before + After images and WIN / LOSS / BREAKEVEN.</small>
                        </span>
                    </label>
                    @error('show_on_website')<small>{{ $message }}</small>@enderror

                    <button class="publish" type="submit">Save Website Result</button>
                </form>
            </div>
        @endif

        @if(
            $tradeIdea->isPublished()
            && ($permissions['close'] ?? false)
        )
            <div class="action-box">
                <h3>Close Trade Idea</h3>
                <p>Close is final for this Trade Idea record.</p>

                <form
                    method="POST"
                    enctype="multipart/form-data"
                    action="{{ route('admin.trade_ideas.close', ['tradeIdea'=>$tradeIdea]) }}"
                    onsubmit="return confirm('Close this Trade Idea?');"
                >
                    @csrf
                    @method('PATCH')

                    <select
                        name="outcome"
                        required
                    >
                        <option value="">Select outcome</option>
                        <option value="WIN">WIN</option>
                        <option value="LOSS">LOSS</option>
                        <option value="BREAKEVEN">BREAKEVEN</option>
                        <option value="CANCELLED">CANCELLED</option>
                        <option value="EXPIRED">EXPIRED</option>
                    </select>

                    <input
                        name="close_price"
                        inputmode="decimal"
                        placeholder="Close price (optional)"
                    >

                    <textarea
                        name="note"
                        maxlength="5000"
                        placeholder="Required close reason / result note"
                        required
                    ></textarea>

                    <label style="display:block;margin:12px 0 6px;font-weight:700">
                        After chart image
                    </label>

                    <input
                        type="file"
                        name="after_chart_image"
                        accept="image/jpeg,image/png,image/webp"
                    >

                    <label style="display:flex;gap:9px;align-items:flex-start;margin:14px 0">
                        <input
                            type="checkbox"
                            name="show_on_website"
                            value="1"
                            style="width:auto;margin-top:3px"
                        >
                        <span>
                            <strong>Show completed result on public website</strong><br>
                            <small>Requires a Before image, After image and WIN / LOSS / BREAKEVEN outcome.</small>
                        </span>
                    </label>

                    <button
                        class="close"
                        type="submit"
                    >
                        Close Trade Idea
                    </button>
                </form>
            </div>
        @endif

        <div class="action-box">
            <h3>Share Card Studio</h3>

            <p>
                Open the responsive TradeX share-card studio for Square,
                Portrait or Story output. The existing generic SVG remains
                available for ADMIN-05A distribution compatibility.
            </p>

            <a
                class="action-link publish"
                href="{{ route('admin.trade_ideas.share_card.preview', ['tradeIdea'=>$tradeIdea, 'variant'=>'portrait']) }}"
            >
                Open Responsive Share Card
            </a>

            <a
                class="action-link"
                href="{{ route('admin.trade_ideas.share_card', ['tradeIdea'=>$tradeIdea]) }}"
                target="_blank"
                rel="noopener noreferrer"
            >
                Preview Generic SVG ↗
            </a>
        </div>

        @if(
            (
                $tradeIdea->isPublished()
                || $tradeIdea->isClosed()
            )
            && ($permissions['distribute'] ?? false)
        )
            <div class="action-box">
                <h3>Distribution</h3>

                <p>
                    Queue the current frozen Trade Idea to every configured
                    Telegram / WhatsApp destination. Repeated clicks are
                    idempotent for the same exact payload.
                </p>

                <div
                    style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:10px"
                >
                    <div class="metric">
                        <span>Telegram</span>
                        <strong>
                            {{ ($distributionHealth['telegram']['ready'] ?? false) ? 'READY' : 'NOT READY' }}
                            · {{ $distributionHealth['telegram']['destinations'] ?? 0 }}
                        </strong>
                    </div>

                    <div class="metric">
                        <span>WhatsApp</span>
                        <strong>
                            {{ ($distributionHealth['whatsapp']['ready'] ?? false) ? 'READY' : 'NOT READY' }}
                            · {{ $distributionHealth['whatsapp']['destinations'] ?? 0 }}
                        </strong>
                    </div>
                </div>

                <form
                    method="POST"
                    action="{{ route('admin.trade_ideas.distributions.store', ['tradeIdea'=>$tradeIdea]) }}"
                    onsubmit="return confirm('Queue this Trade Idea to all ready external destinations?');"
                >
                    @csrf

                    <button
                        class="publish"
                        type="submit"
                    >
                        Distribute Now
                    </button>
                </form>

                <div
                    class="integrity-note"
                    style="margin-top:10px"
                >
                    Auto Publish:
                    <strong>{{ ($distributionHealth['auto']['on_publish'] ?? false) ? 'ON' : 'OFF' }}</strong>
                    · Auto Update:
                    <strong>{{ ($distributionHealth['auto']['on_update'] ?? false) ? 'ON' : 'OFF' }}</strong>
                    · Auto Close:
                    <strong>{{ ($distributionHealth['auto']['on_close'] ?? false) ? 'ON' : 'OFF' }}</strong>
                </div>
            </div>
        @endif

        <div class="action-box">
            <h3>Delivery History</h3>

            <p>
                Latest 30 external delivery records. Raw destination values are
                encrypted in the database and masked here.
            </p>

            @forelse($distributions as $distribution)
                <div
                    style="padding:10px;border:1px solid rgba(255,255,255,.06);border-radius:9px;margin-bottom:8px"
                >
                    <div
                        style="display:flex;justify-content:space-between;gap:8px;align-items:center"
                    >
                        <strong style="font-size:10px">
                            {{ $distribution->channel }}
                            · {{ $distribution->event_type }}
                        </strong>

                        <span
                            style="font-size:9px;font-weight:800"
                        >
                            {{ $distribution->status }}
                        </span>
                    </div>

                    <div
                        style="margin-top:5px;font-size:9px;opacity:.58;line-height:1.5"
                    >
                        {{ $distribution->maskedDestination() }}
                        · Attempts {{ $distribution->attempt_count }}

                        @if($distribution->provider_message_id)
                            · Provider ID {{ $distribution->provider_message_id }}
                        @endif
                    </div>

                    @if($distribution->last_error_message)
                        <div
                            style="margin-top:6px;font-size:9px;color:#ff9d9d"
                        >
                            {{ $distribution->last_error_code }}
                            · {{ $distribution->last_error_message }}
                        </div>
                    @endif

                    @if(
                        ($permissions['distribute'] ?? false)
                        && $distribution->isFailed()
                    )
                        <form
                            method="POST"
                            action="{{ route('admin.trade_ideas.distributions.retry', ['tradeIdea'=>$tradeIdea, 'distribution'=>$distribution]) }}"
                            style="margin-top:8px"
                        >
                            @csrf

                            <button
                                class="update"
                                type="submit"
                            >
                                Retry Failed Delivery
                            </button>
                        </form>
                    @endif
                </div>
            @empty
                <div class="optional-empty">
                    No Telegram / WhatsApp delivery has been queued yet.
                </div>
            @endforelse
        </div>

        <div class="integrity-note">
            <strong>ADMIN-05A boundary:</strong><br>
            Global Telegram / WhatsApp transport is implemented here.
            User-specific referral share cards are supported by the reusable
            share-card service, but per-user Telegram DM is not invented because
            the current User model has no Telegram recipient identifier.
        </div>
    </aside>
</div>
@endsection

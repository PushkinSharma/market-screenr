<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0F5132">
    <title>{{ isset($title) ? $title.' — Market Screenr' : 'Market Screenr' }}</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=instrument-sans:500,600|inter:400,500,600" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    <script src="https://cdn.jsdelivr.net/npm/apexcharts@3.54.1/dist/apexcharts.min.js"></script>
</head>
<body
    class="min-h-screen antialiased"
    style="background-color: var(--bg-canvas); color: var(--ink-primary);"
    x-data="{
        mobileNav: false,
        searchOpen: false,
        query: '',
        activeIdx: 0,
        items: @js($navSearch ?? []),
        get matches() {
            const q = this.query.trim().toLowerCase();
            if (!q) return this.items.slice(0, 8);
            return this.items.filter(i =>
                i.symbol.toLowerCase().includes(q) ||
                i.name.toLowerCase().includes(q) ||
                i.sector.toLowerCase().includes(q)
            ).slice(0, 10);
        },
        openSearch() {
            this.searchOpen = true;
            this.query = '';
            this.activeIdx = 0;
            this.$nextTick(() => this.$refs.cmdInput?.focus());
        },
        goSelected() {
            const list = this.matches;
            if (list[this.activeIdx]) {
                window.location = list[this.activeIdx].url;
            }
        }
    }"
    x-on:keydown.window.meta.k.prevent="openSearch()"
    x-on:keydown.window.ctrl.k.prevent="openSearch()"
    x-on:keydown.window.escape="searchOpen = false; mobileNav = false"
>
    @php
        $routeName = request()->route()?->getName() ?? '';
        $familyEnabled = $navFamily['enabled'] ?? false;
    @endphp

    <div class="min-h-screen flex">
        {{-- Mobile Sidebar Backdrop --}}
        <div
            x-show="mobileNav"
            x-cloak
            x-on:click="mobileNav = false"
            class="fixed inset-0 z-40 bg-black/30 lg:hidden"
        ></div>

        {{-- Persistent Left Navigation Rail --}}
        <aside
            :class="mobileNav ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'"
            class="fixed lg:sticky top-0 left-0 z-50 h-screen w-[244px] shrink-0 flex flex-col border-r transition-transform duration-200 ease-out"
            style="background-color: var(--bg-subtle); border-color: var(--border-subtle);"
        >
            {{-- Masthead Wordmark --}}
            <div class="h-14 px-5 flex items-center justify-between border-b" style="border-color: var(--border-subtle);">
                <a href="{{ $familyEnabled ? route('family.dashboard') : route('screener') }}" class="flex items-center gap-2.5">
                    <img src="{{ asset('favicon.svg') }}" alt="" class="w-7 h-7 rounded-md shrink-0" />
                    <span class="text-[16px] font-semibold tracking-tight" style="font-family: var(--font-display); color: var(--ink-primary);">
                        Market Screenr
                    </span>
                </a>
                <button type="button" x-on:click="mobileNav = false" class="lg:hidden p-1 text-lg" style="color: var(--ink-secondary);" aria-label="Close navigation">×</button>
            </div>

            {{-- Instant Search Trigger --}}
            <div class="px-3.5 pt-3.5 pb-2">
                <button
                    type="button"
                    x-on:click="openSearch()"
                    class="w-full h-9 px-3 rounded-lg border flex items-center justify-between text-[13px] cursor-pointer"
                    style="background-color: var(--bg-surface); border-color: var(--border-strong); color: var(--ink-muted);"
                >
                    <span class="flex items-center gap-2">
                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/></svg>
                        Jump to stock…
                    </span>
                    <kbd class="text-[12px] px-1.5 py-0.5 rounded border num" style="background-color: var(--bg-canvas); border-color: var(--border-subtle); color: var(--ink-secondary);">⌘K</kbd>
                </button>
            </div>

            {{-- Primary Navigation Groups --}}
            <nav class="flex-1 overflow-y-auto px-3 py-2 space-y-6">
                @if($familyEnabled)
                    <div class="space-y-1">
                        <div class="px-2.5 pb-1 text-[13px] font-medium" style="color: var(--ink-muted);">Family office</div>

                        <a
                            href="{{ route('family.dashboard') }}"
                            @class([
                                'flex items-center justify-between px-2.5 py-2 rounded-lg text-[14px] font-medium transition-colors',
                                'bg-white shadow-[0_1px_2px_rgba(17,20,24,0.06)]' => $routeName === 'family.dashboard',
                                'hover:bg-black/[0.04]' => $routeName !== 'family.dashboard',
                            ])
                            style="color: {{ $routeName === 'family.dashboard' ? 'var(--accent-primary)' : 'var(--ink-primary)' }};"
                        >
                            <span class="flex items-center gap-2.5">
                                <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M3 13h8V3H3v10zm10 8h8V11h-8v10zM3 21h8v-6H3v6zm10-10h8V3h-8v8z"/></svg>
                                Portfolio &amp; Radar
                            </span>
                        </a>

                        @if(\Illuminate\Support\Facades\Route::has('family.alpha-lab'))
                            <a
                                href="{{ route('family.alpha-lab') }}"
                                @class([
                                    'flex items-center justify-between px-2.5 py-2 rounded-lg text-[14px] font-medium transition-colors',
                                    'bg-white shadow-[0_1px_2px_rgba(17,20,24,0.06)]' => $routeName === 'family.alpha-lab',
                                    'hover:bg-black/[0.04]' => $routeName !== 'family.alpha-lab',
                                ])
                                style="color: {{ $routeName === 'family.alpha-lab' ? 'var(--accent-primary)' : 'var(--ink-primary)' }};"
                            >
                                <span class="flex items-center gap-2.5">
                                    <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"/></svg>
                                    Alpha Lab 2027
                                </span>
                                @if(($navFamily['open_alpha'] ?? 0) > 0)
                                    <span class="text-[13px] num" style="color: var(--ink-secondary);">{{ $navFamily['open_alpha'] }}</span>
                                @endif
                            </a>
                        @endif

                        @if(\Illuminate\Support\Facades\Route::has('family.tax-planner'))
                            <a
                                href="{{ route('family.tax-planner') }}"
                                @class([
                                    'flex items-center justify-between px-2.5 py-2 rounded-lg text-[14px] font-medium transition-colors',
                                    'bg-white shadow-[0_1px_2px_rgba(17,20,24,0.06)]' => $routeName === 'family.tax-planner',
                                    'hover:bg-black/[0.04]' => $routeName !== 'family.tax-planner',
                                ])
                                style="color: {{ $routeName === 'family.tax-planner' ? 'var(--accent-primary)' : 'var(--ink-primary)' }};"
                            >
                                <span class="flex items-center gap-2.5">
                                    <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                                    Tax &amp; Apr '27
                                </span>
                                @if($navFamily['has_tax_lock'] ?? false)
                                    <span class="w-2 h-2 rounded-full" style="background-color: var(--negative);" title="FY26-27 equity LTCG lock active"></span>
                                @endif
                            </a>
                        @endif
                    </div>
                @endif

                <div class="space-y-1">
                    <div class="px-2.5 pb-1 text-[13px] font-medium" style="color: var(--ink-muted);">Market research</div>

                    <a
                        href="{{ route('momentum') }}"
                        @class([
                            'flex items-center justify-between px-2.5 py-2 rounded-lg text-[14px] font-medium transition-colors',
                            'bg-white shadow-[0_1px_2px_rgba(17,20,24,0.06)]' => $routeName === 'momentum',
                            'hover:bg-black/[0.04]' => $routeName !== 'momentum',
                        ])
                        style="color: {{ $routeName === 'momentum' ? 'var(--accent-primary)' : 'var(--ink-primary)' }};"
                    >
                        <span class="flex items-center gap-2.5">
                            <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M3 17l6-6 4 4 8-8m0 0h-5m5 0v5"/></svg>
                            Momentum &amp; Sectors
                        </span>
                    </a>

                    <a
                        href="{{ route('screener') }}"
                        @class([
                            'flex items-center justify-between px-2.5 py-2 rounded-lg text-[14px] font-medium transition-colors',
                            'bg-white shadow-[0_1px_2px_rgba(17,20,24,0.06)]' => $routeName === 'screener' || $routeName === 'company',
                            'hover:bg-black/[0.04]' => $routeName !== 'screener' && $routeName !== 'company',
                        ])
                        style="color: {{ ($routeName === 'screener' || $routeName === 'company') ? 'var(--accent-primary)' : 'var(--ink-primary)' }};"
                    >
                        <span class="flex items-center gap-2.5">
                            <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h10"/></svg>
                            India Screener
                        </span>
                        @if(($navScreenerCount ?? 0) > 0)
                            <span class="text-[13px] num" style="color: var(--ink-secondary);">{{ $navScreenerCount }}</span>
                        @endif
                    </a>

                    <a
                        href="{{ route('preset') }}"
                        @class([
                            'flex items-center justify-between px-2.5 py-2 rounded-lg text-[14px] font-medium transition-colors',
                            'bg-white shadow-[0_1px_2px_rgba(17,20,24,0.06)]' => $routeName === 'preset',
                            'hover:bg-black/[0.04]' => $routeName !== 'preset',
                        ])
                        style="color: {{ $routeName === 'preset' ? 'var(--accent-primary)' : 'var(--ink-primary)' }};"
                    >
                        <span class="flex items-center gap-2.5">
                            <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4"/></svg>
                            Score Weights
                        </span>
                    </a>
                </div>

                @if(! empty($navFamily['probation_links']))
                    <div class="space-y-1">
                        <div class="px-2.5 pb-1 text-[13px] font-medium" style="color: var(--ink-muted);">Probation watch</div>
                        @foreach($navFamily['probation_links'] as $plink)
                            <a
                                href="{{ $plink['url'] }}"
                                class="flex items-center justify-between px-2.5 py-1.5 rounded-lg text-[13px] hover:bg-black/[0.04] transition-colors"
                                style="color: var(--ink-secondary);"
                            >
                                <span class="font-medium" style="color: var(--ink-primary);">{{ $plink['symbol'] }}</span>
                                <span class="w-1.5 h-1.5 rounded-full" style="background-color: var(--warning);"></span>
                            </a>
                        @endforeach
                    </div>
                @endif
            </nav>

            {{-- Footer Status Strip (Benchmark + Privacy Vault State) --}}
            <div class="p-3.5 border-t space-y-2 text-[13px]" style="border-color: var(--border-subtle);">
                @if($navBenchmark)
                    <div class="flex items-center justify-between">
                        <span style="color: var(--ink-secondary);">{{ $navBenchmark['label'] }}</span>
                        <span class="num font-medium" style="color: var(--ink-primary);">
                            {{ number_format($navBenchmark['close'], 0) }}
                            @if($navBenchmark['change_pct'] !== null)
                                <span style="color: {{ $navBenchmark['change_pct'] >= 0 ? 'var(--positive)' : 'var(--negative)' }};">
                                    {{ $navBenchmark['change_pct'] >= 0 ? '+' : '' }}{{ number_format($navBenchmark['change_pct'], 1) }}%
                                </span>
                            @endif
                        </span>
                    </div>
                @endif
                @if($familyEnabled)
                    <div class="flex items-center gap-2" style="color: var(--ink-secondary);">
                        <span class="w-2 h-2 rounded-full shrink-0" style="background-color: {{ ($navFamily['is_demo'] ?? false) ? 'var(--warning)' : 'var(--positive)' }};"></span>
                        <span>{{ ($navFamily['is_demo'] ?? false) ? 'Demo fixture active' : 'Private local vault' }}</span>
                    </div>
                @endif
            </div>
        </aside>

        {{-- Main Workspace Column --}}
        <div class="flex-1 min-w-0 flex flex-col">
            {{-- Slim Sticky Top Bar --}}
            <header
                class="sticky top-0 z-30 h-14 px-4 sm:px-8 border-b flex items-center justify-between gap-4 backdrop-blur-md"
                style="background-color: rgba(255, 255, 255, 0.88); border-color: var(--border-subtle);"
            >
                <div class="flex items-center gap-3 min-w-0">
                    <button
                        type="button"
                        x-on:click="mobileNav = true"
                        class="lg:hidden p-1.5 rounded-md border"
                        style="border-color: var(--border-strong); color: var(--ink-primary);"
                        aria-label="Open navigation"
                    >
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
                    </button>
                    <div class="text-[13px] truncate" style="color: var(--ink-secondary);">
                        @if(str_starts_with($routeName, 'family.'))
                            <span>Family office</span>
                            <span class="mx-1.5" style="color: var(--border-strong);">/</span>
                            <span class="font-medium" style="color: var(--ink-primary);">{{ $title ?? 'Overview' }}</span>
                        @elseif($routeName === 'company')
                            @php $routeCompany = request()->route('company'); @endphp
                            <a href="{{ route('screener') }}" class="hover:underline">India Screener</a>
                            <span class="mx-1.5" style="color: var(--border-strong);">/</span>
                            <span class="font-medium" style="color: var(--ink-primary);">{{ is_object($routeCompany) ? $routeCompany->symbol : ($title ?? 'Company') }}</span>
                        @else
                            <span>Market research</span>
                            <span class="mx-1.5" style="color: var(--border-strong);">/</span>
                            <span class="font-medium" style="color: var(--ink-primary);">{{ $title ?? 'India Screener' }}</span>
                        @endif
                    </div>
                </div>

                <div class="flex items-center gap-3 shrink-0">
                    <button
                        type="button"
                        x-on:click="openSearch()"
                        class="hidden sm:inline-flex items-center gap-2 px-3 h-8 rounded-md border text-[13px] cursor-pointer hover:bg-[#F8F8F6] transition-colors"
                        style="border-color: var(--border-subtle); color: var(--ink-secondary);"
                    >
                        <span>Quick jump</span>
                        <kbd class="text-[11px] px-1.5 py-0.5 rounded border num" style="background-color: var(--bg-canvas); border-color: var(--border-subtle);">⌘K</kbd>
                    </button>
                    <button
                        type="button"
                        x-on:click="openSearch()"
                        class="sm:hidden px-2.5 h-8 rounded-md border text-[13px]"
                        style="border-color: var(--border-strong); color: var(--ink-secondary);"
                    >Search</button>
                </div>
            </header>

            {{-- Full-Width Generous Content Canvas --}}
            <main class="flex-1 w-full max-w-[1440px] mx-auto px-4 sm:px-8 py-6 sm:py-8">
                {{ $slot }}
            </main>
        </div>
    </div>

    {{-- Instant ⌘K Stock Jump Modal --}}
    <div
        x-show="searchOpen"
        x-cloak
        class="fixed inset-0 z-50 flex items-start justify-center pt-[12vh] px-4 bg-black/35 backdrop-blur-[2px]"
        x-on:click.self="searchOpen = false"
    >
        <div class="w-full max-w-lg rounded-xl border shadow-2xl overflow-hidden" style="background-color: var(--bg-surface); border-color: var(--border-strong);">
            <div class="flex items-center gap-3 px-4 border-b" style="border-color: var(--border-subtle);">
                <svg class="w-4 h-4 shrink-0" style="color: var(--ink-muted);" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/></svg>
                <input
                    x-ref="cmdInput"
                    x-model="query"
                    x-on:input="activeIdx = 0"
                    x-on:keydown.down.prevent="activeIdx = Math.min(matches.length - 1, activeIdx + 1)"
                    x-on:keydown.up.prevent="activeIdx = Math.max(0, activeIdx - 1)"
                    x-on:keydown.enter.prevent="goSelected()"
                    type="text"
                    placeholder="Jump to any synced stock (e.g. RELIANCE, HDFCBANK, TCS)…"
                    class="w-full h-12 text-[14px] bg-transparent outline-none"
                    style="color: var(--ink-primary);"
                />
                <span class="text-[12px]" style="color: var(--ink-muted);">ESC</span>
            </div>
            <div class="max-h-80 overflow-y-auto desk-divide-y">
                <template x-for="(item, idx) in matches" :key="item.id">
                    <a
                        :href="item.url"
                        x-on:mouseenter="activeIdx = idx"
                        :style="activeIdx === idx ? 'background-color: var(--accent-soft);' : ''"
                        class="flex items-center justify-between px-4 py-2.5 text-[14px]"
                    >
                        <div class="min-w-0">
                            <span class="font-medium" style="color: var(--ink-primary);" x-text="item.symbol"></span>
                            <span class="ml-2 text-[13px] truncate" style="color: var(--ink-secondary);" x-text="item.name !== item.symbol ? item.name : ''"></span>
                        </div>
                        <span class="text-[13px] shrink-0 ml-3" style="color: var(--ink-muted);" x-text="item.sector"></span>
                    </a>
                </template>
                <div x-show="matches.length === 0" class="px-4 py-8 text-center text-[13px]" style="color: var(--ink-muted);">
                    No matching stocks found.
                </div>
            </div>
        </div>
    </div>

    @livewireScripts
</body>
</html>

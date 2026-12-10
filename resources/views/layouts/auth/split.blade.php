@php
    if (request()->routeIs('password.request', 'password.reset')) {
        $eyebrow = 'Recuperação de acesso';
        $subtitle = 'Redefina sua senha com segurança para voltar a acessar sua conta.';
        $stations = [
            ['label' => 'Solicitação de link', 'actor' => 'Você', 'note' => 'informe o e-mail cadastrado na conta'],
            ['label' => 'Envio por e-mail', 'actor' => 'Sistema', 'note' => 'link temporário enviado ao seu endereço'],
            ['label' => 'Nova senha', 'actor' => 'Você', 'note' => 'defina uma senha seguindo as regras de segurança'],
            ['label' => 'Acesso restaurado', 'actor' => 'Conta ativa', 'note' => 'entre novamente com suas credenciais'],
        ];
    } elseif (request()->routeIs('password.confirm')) {
        $eyebrow = 'Confirmação de segurança';
        $subtitle = 'Esta área exige confirmar sua senha atual antes de prosseguir.';
        $stations = [
            ['label' => 'Área protegida', 'actor' => 'Sistema', 'note' => 'ação sensível na sua conta'],
            ['label' => 'Confirmação', 'actor' => 'Você', 'note' => 'informe sua senha atual'],
            ['label' => 'Acesso liberado', 'actor' => 'Sessão validada', 'note' => 'continue de onde parou'],
        ];
    } else {
        $eyebrow = 'Percurso do estágio';
        $subtitle = 'Cada estágio passa por estas etapas, com os responsáveis indicados em cada uma.';
        $stations = [
            ['label' => 'Solicitação enviada', 'actor' => 'Discente', 'note' => 'dados do estágio, concedente e supervisor'],
            ['label' => 'Em análise', 'actor' => 'Setor de Estágio', 'note' => 'conferência e pedidos de correção'],
            ['label' => 'Em formalização', 'actor' => 'Setor de Estágio', 'note' => 'termo de compromisso e plano de atividades'],
            ['label' => 'Aguardando assinaturas', 'actor' => 'Discente · Concedente · Direção', 'note' => 'assinatura dos documentos gerados'],
            ['label' => 'Em andamento', 'actor' => 'Discente · Supervisor · Setor de Estágio', 'note' => 'jornada, pausas e alterações'],
            ['label' => 'Concluído', 'actor' => 'Orientador · Supervisor · Setor de Estágio', 'note' => 'avaliações, notas e carga horária cumprida'],
        ];
    }
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="auth-shell">
    <head>
        @include('partials.head')
        <script>
            if (sessionStorage.getItem('sge_auth_split_animated')) {
                document.documentElement.dataset.authNoAnim = '1';
            } else {
                sessionStorage.setItem('sge_auth_split_animated', '1');
            }
        </script>
        <style>
            @keyframes sge-route-fill { from { transform: scaleY(0); } to { transform: scaleY(1); } }
            @keyframes sge-check-travel { from { transform: translateY(var(--sge-travel, 0px)); } to { transform: translateY(0); } }
            @keyframes sge-station-in { from { opacity: 0; transform: translateX(-6px); } to { opacity: 1; transform: none; } }
            @keyframes sge-dot-in { from { opacity: 0; transform: scale(0.6); } to { opacity: 1; transform: scale(1); } }
            @media (prefers-reduced-motion: no-preference) {
                html:not([data-auth-no-anim="1"]) .sge-route-fill { transform-origin: top; animation: sge-route-fill var(--sge-seg-duration, 240ms) linear var(--sge-delay, 120ms) both; }
                html:not([data-auth-no-anim="1"]) .sge-check-travel { animation: sge-check-travel var(--sge-travel-duration, 1200ms) linear 120ms both; }
                html:not([data-auth-no-anim="1"]) .sge-station { animation: sge-station-in .4s ease-out var(--sge-delay, 120ms) both; }
                html:not([data-auth-no-anim="1"]) .sge-dot-in { animation: sge-dot-in .25s ease-out var(--sge-delay, 120ms) both; }
            }
        </style>
    </head>
    <body class="min-h-screen bg-white text-zinc-900 antialiased dark:bg-neutral-950 dark:text-zinc-100">
        <div class="grid min-h-svh lg:grid-cols-[minmax(0,1fr)_32rem] xl:grid-cols-[minmax(0,1fr)_38rem]">
            <aside class="sge-dot-grid relative isolate hidden overflow-hidden border-r border-zinc-200 bg-zinc-50 text-zinc-900 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-100 lg:flex">
                <div class="relative flex w-full flex-col gap-10 px-12 py-12 xl:px-20 xl:py-14">
                    <a href="{{ route('home') }}" class="inline-flex items-center gap-3.5 self-start" wire:navigate>
                        <x-app-logo-icon class="size-12 text-brand" />
                        <span class="text-xl font-semibold tracking-tight text-zinc-900 dark:text-white xl:text-2xl">{{ config('app.name') }}</span>
                    </a>

                    <div>
                        <p class="font-mono text-xs uppercase tracking-[0.2em] text-brand">{{ $eyebrow }}</p>
                        <p class="mt-2 max-w-md text-sm text-zinc-600 dark:text-zinc-400">{{ $subtitle }}</p>
                    </div>

                    <ol id="sge-auth-timeline" @class([
                        'relative flex flex-col pl-12',
                        'flex-1' => count($stations) >= 6,
                    ])>
                        @foreach ($stations as $index => $station)
                            @php($isLast = $loop->last)
                            <li data-sge-station-li @if ($loop->first) data-sge-first-li @endif @if ($isLast) data-sge-last-li @endif @class([
                                'relative',
                                'flex-1 pb-6' => ! $isLast && count($stations) >= 6,
                                'pb-7' => ! $isLast && count($stations) < 6,
                            ])>
                                @if (! $isLast)
                                    {{-- Segmento de trilho até o centro da próxima bolinha --}}
                                    <div aria-hidden="true" class="absolute -bottom-4.5 -left-[37px] top-4.5 w-0.5 bg-zinc-200 dark:bg-zinc-800">
                                        <div data-sge-route-seg class="sge-route-fill h-full w-full bg-brand/60"></div>
                                    </div>
                                @endif
                                @if ($isLast)
                                    <div data-sge-check-travel aria-hidden="true" class="sge-check-travel absolute -left-12 top-1.5 z-20 size-6">
                                        {{-- Cauda do meteoro (acompanha toda a extensão do trilho acima do check) --}}
                                        <span class="pointer-events-none absolute -bottom-16 left-1/2 -z-10 h-[var(--sge-tail-outer,34rem)] w-80 -translate-x-1/2 rounded-full bg-gradient-to-t from-emerald-500/20 via-emerald-500/10 to-transparent blur-3xl dark:from-brand/15 dark:via-brand/7 dark:to-transparent"></span>
                                        <span class="pointer-events-none absolute -bottom-6 left-1/2 -z-10 h-[var(--sge-tail-inner,24rem)] w-28 -translate-x-1/2 rounded-full bg-gradient-to-t from-emerald-500/20 via-emerald-500/10 to-transparent blur-2xl dark:from-brand/16 dark:via-brand/8 dark:to-transparent"></span>
                                        {{-- Núcleo centralizado no check --}}
                                        <span class="pointer-events-none absolute left-1/2 top-1/2 -z-10 size-24 -translate-x-1/2 -translate-y-1/2 rounded-full bg-emerald-500/24 blur-xl dark:bg-brand/22"></span>
                                        <span class="relative z-10 flex size-6 items-center justify-center rounded-full border-2 border-brand bg-brand text-white dark:text-zinc-950">
                                            <flux:icon.check variant="micro" class="size-3.5" />
                                        </span>
                                    </div>
                                @else
                                    <span aria-hidden="true" class="sge-dot-in absolute -left-12 top-1.5 z-10 flex size-6 items-center justify-center rounded-full border-2 border-brand bg-zinc-50 dark:bg-zinc-900">
                                        <span class="size-1.5 rounded-full bg-brand"></span>
                                    </span>
                                @endif
                                <div class="sge-station">
                                    <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
                                        <span class="font-mono text-xs tabular-nums text-zinc-400 dark:text-zinc-600">{{ str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) }}</span>
                                        <span class="text-xl font-semibold tracking-tight text-zinc-900 dark:text-white xl:text-2xl">{{ $station['label'] }}</span>
                                    </div>
                                    <div class="mt-1 flex flex-wrap gap-x-3 pl-9 text-sm">
                                        <span class="font-medium text-brand">{{ $station['actor'] }}</span>
                                        <span class="text-zinc-600 dark:text-zinc-400">{{ $station['note'] }}</span>
                                    </div>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                    <script>
                        (() => {
                            const timeline = document.getElementById('sge-auth-timeline');
                            const items = timeline ? Array.from(timeline.querySelectorAll('[data-sge-station-li]')) : [];
                            const checkEl = timeline?.querySelector('[data-sge-check-travel]');
                            if (items.length < 2 || ! checkEl) return;

                            const speedPxPerSec = 520;
                            const baseDelayMs = 120;
                            const tops = items.map((el) => el.getBoundingClientRect().top);
                            const totalDist = tops[tops.length - 1] - tops[0];
                            const totalMs = Math.max(200, Math.round((totalDist / speedPxPerSec) * 1000));

                            checkEl.style.setProperty('--sge-travel', `${-totalDist}px`);
                            checkEl.style.setProperty('--sge-travel-duration', `${totalMs}ms`);
                            checkEl.style.setProperty('--sge-tail-outer', `${Math.round(totalDist + 112)}px`);
                            checkEl.style.setProperty('--sge-tail-inner', `${Math.round(totalDist * 0.8 + 48)}px`);

                            items.forEach((li, i) => {
                                const delayMs = baseDelayMs + Math.round(((tops[i] - tops[0]) / speedPxPerSec) * 1000);
                                li.style.setProperty('--sge-delay', `${delayMs}ms`);
                                const seg = li.querySelector('[data-sge-route-seg]');
                                if (seg && i < items.length - 1) {
                                    const segDist = tops[i + 1] - tops[i];
                                    const segMs = Math.max(80, Math.round((segDist / speedPxPerSec) * 1000));
                                    seg.style.setProperty('--sge-seg-duration', `${segMs}ms`);
                                }
                            });
                        })();
                    </script>

                    @if (request()->routeIs('password.request', 'password.reset'))
                        <div class="mt-auto max-w-md border-t border-zinc-200 pt-6 dark:border-zinc-800">
                            <p class="font-mono text-xs uppercase tracking-[0.2em] text-zinc-500 dark:text-zinc-400">Orientações de acesso</p>
                            <p class="mt-2 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                                Confira a caixa de spam caso o e-mail demore alguns minutos. Se não tiver mais acesso ao endereço cadastrado, procure o Setor de Estágio do seu campus.
                            </p>
                        </div>
                    @endif
                </div>
            </aside>

            <div @class([
                'relative flex flex-col items-center px-6 py-10 md:px-10',
                'justify-center lg:justify-start lg:pb-12 lg:pt-[18vh]' => request()->routeIs('password.reset'),
                'justify-center' => ! request()->routeIs('password.reset'),
            ])>
                <div class="absolute right-6 top-6">
                    <x-theme-toggle />
                </div>
                <div class="flex w-full max-w-sm flex-col gap-6">
                    <a href="{{ route('home') }}" class="flex justify-center" wire:navigate>
                        <x-app-logo-icon class="size-14 text-brand" />
                        <span class="sr-only">{{ config('app.name') }}</span>
                    </a>
                    <div class="flex flex-col gap-6">
                        {{ $slot }}
                    </div>
                </div>
            </div>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>

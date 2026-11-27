<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Orders Service</title>
    <style>
        :root { --a: #818cf8; --b: #c084fc; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            min-height: 100vh; display: grid; place-items: center; padding: 24px;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; line-height: 1.5; color: #e5e7eb;
            background:
                radial-gradient(60rem 40rem at 10% 0%, color-mix(in srgb, var(--a) 28%, transparent), transparent 70%),
                radial-gradient(50rem 40rem at 100% 100%, color-mix(in srgb, var(--b) 24%, transparent), transparent 70%),
                #0b1020;
        }
        main {
            width: 100%; max-width: 640px; padding: 40px; border-radius: 24px;
            background: rgba(255, 255, 255, .05); border: 1px solid rgba(255, 255, 255, .1);
            box-shadow: 0 30px 80px rgba(0, 0, 0, .45); backdrop-filter: blur(12px);
            animation: rise .6s ease-out both;
        }
        .icon { width: 64px; height: 64px; border-radius: 18px; display: grid; place-items: center; background: linear-gradient(135deg, var(--a), var(--b)); }
        .icon svg { width: 32px; height: 32px; fill: none; stroke: #0b1020; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
        h1 {
            margin-top: 24px; font-size: clamp(2rem, 7vw, 2.75rem); line-height: 1.15; letter-spacing: -.02em;
            background: linear-gradient(90deg, var(--a), var(--b)); -webkit-background-clip: text; background-clip: text; color: transparent;
        }
        .tag { margin-top: 8px; font-size: 1.1rem; color: #cbd5e1; }
        .chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 20px; }
        .chips span { padding: 4px 12px; border-radius: 999px; font-size: .85rem; border: 1px solid rgba(255, 255, 255, .14); }
        h2 { margin: 32px 0 10px; font-size: .75rem; font-weight: 600; letter-spacing: .12em; text-transform: uppercase; color: #94a3b8; }
        ul { list-style: none; display: grid; gap: 8px; }
        li { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 12px 14px; border-radius: 12px; background: rgba(0, 0, 0, .25); }
        code { font-family: ui-monospace, "Cascadia Code", Consolas, monospace; font-size: .9rem; }
        .method { min-width: 52px; text-align: center; font-size: .75rem; font-weight: 700; padding: 2px 8px; border-radius: 6px; color: #0b1020; background: var(--a); }
        .what, .none { color: #94a3b8; font-size: .9rem; }
        .what { margin-left: auto; }
        dl { display: grid; grid-template-columns: auto 1fr; gap: 8px 16px; font-size: .9rem; }
        dt { color: #94a3b8; }
        @keyframes rise { from { opacity: 0; transform: translateY(14px); } }
        @media (prefers-reduced-motion: reduce) { main { animation: none; } }
        @media (max-width: 480px) { main { padding: 24px; } .what { margin-left: 0; width: 100%; } }
    </style>
</head>
<body>
    <main>
        <div class="icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/></svg></div>
        <h1>Orders Service</h1>
        <p class="tag">Takes orders and decides how each one ends.</p>
        <div class="chips"><span><code>orders_service</code></span><span>Laravel · MySQL</span><span>RabbitMQ</span></div>

        <section>
            <h2>HTTP endpoints</h2>
            <ul>
                <li><span class="method">POST</span><code>/orders/create</code><span class="what">Create an order</span></li>
                <li><span class="method">GET</span><code>/orders/all</code><span class="what">All orders, filtered and paginated</span></li>
                <li><span class="method">GET</span><code>/orders/stats</code><span class="what">Order statistics of a period</span></li>
                <li><span class="method">GET</span><code>/orders/&#123;id&#125;</code><span class="what">Order status and payment link</span></li>
            </ul>
        </section>

        <section>
            <h2>Events</h2>
            <dl>
                <dt>Listens</dt><dd>ProductsReservationConfirmed · ProductsReservationFailed · ProductsReservationCanceled · ProductsReservationShipped · ProductsReservationUnavailable · PaymentCreated · PaymentFailed · PaymentCanceled · PaymentAccepted · PaymentRejected · PaymentRefunded</dd>
                <dt>Emits</dt><dd>OrderCreated · OrderPending · OrderFailed · OrderCompleted</dd>
            </dl>
        </section>
    </main>
</body>
</html>

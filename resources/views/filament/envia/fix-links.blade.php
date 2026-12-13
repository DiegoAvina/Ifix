{{--
    Botones "a dónde ir a corregirlo" (ShippingFixLinks). $links: array de {label, url}.
    Se abren en otra pestaña para no perder el pedido.
--}}
@if (! empty($links))
    <div style="display:flex;flex-wrap:wrap;gap:.4rem;margin-top:.5rem">
        @foreach ($links as $link)
            <a href="{{ $link['url'] }}" target="_blank" rel="noopener"
                style="display:inline-flex;align-items:center;gap:.3rem;padding:.3rem .65rem;border-radius:.5rem;font-size:.8125rem;font-weight:600;background:#f59e0b;color:#1f2937;text-decoration:none">
                <span aria-hidden="true">✎</span> {{ $link['label'] }} <span aria-hidden="true" style="opacity:.7">↗</span>
            </a>
        @endforeach
    </div>
@endif

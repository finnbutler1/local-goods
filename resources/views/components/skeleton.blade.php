{{--
  Grey placeholder shapes for an area that fills in after the page loads
  (only where something really loads: today the embedded Stripe Checkout).
  Hidden from screen readers; the container carries aria-busy and a polite
  "Loading…" line (resources/js/skeleton.js). Shown only when JavaScript runs
  (`.js` on <html>), so nobody waits on a skeleton that can never be replaced.
  Static grey unless motion is allowed; hidden in print.
--}}
@props(['lines' => 3, 'height' => null])

<div {{ $attributes->class(['skeleton']) }} aria-hidden="true" data-skeleton
     @if ($height) style="--skeleton-h: {{ $height }}" @endif>
    @for ($i = 0; $i < max(1, (int) $lines); $i++)
        <span class="skeleton-line"></span>
    @endfor
</div>

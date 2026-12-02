<x-folio-page size="A4" background="#ffffff">
  <rect x="0" y="0" width="794" height="150" fill="#1a1a2e"/>
  <text x="48" y="70" font-family="Poppins, sans-serif" font-size="34" font-weight="700" fill="#ffffff">{{ $invoice['number'] }}</text>
  <text x="48" y="104" font-family="Poppins, sans-serif" font-size="14" fill="#c9c9e0">{{ $invoice['date'] }} · {{ $invoice['customer'] }}</text>

  <text x="48" y="200" font-family="Poppins, sans-serif" font-size="12" fill="#888888">DESCRIPTION</text>
  <text x="560" y="200" font-family="Poppins, sans-serif" font-size="12" fill="#888888">QTY × PRICE</text>
  <text x="746" y="200" font-family="Poppins, sans-serif" font-size="12" fill="#888888" text-anchor="end">AMOUNT</text>
  <line x1="48" y1="214" x2="746" y2="214" stroke="#dddddd" stroke-width="1"/>

  @foreach ($invoice['items'] as $i => $item)
    <text x="48" y="{{ 248 + $i * 34 }}" font-family="Poppins, sans-serif" font-size="14" fill="#1a1a1a">{{ $item['desc'] }}</text>
    <text x="560" y="{{ 248 + $i * 34 }}" font-family="Poppins, sans-serif" font-size="14" fill="#555555">{{ $item['qty'] }} × ${{ number_format($item['price'], 2) }}</text>
    <text x="746" y="{{ 248 + $i * 34 }}" font-family="Poppins, sans-serif" font-size="14" fill="#1a1a1a" text-anchor="end">${{ number_format($item['qty'] * $item['price'], 2) }}</text>
  @endforeach

  <line x1="48" y1="{{ 248 + count($invoice['items']) * 34 }}" x2="746" y2="{{ 248 + count($invoice['items']) * 34 }}" stroke="#1a1a2e" stroke-width="2"/>
  <text x="560" y="{{ 282 + count($invoice['items']) * 34 }}" font-family="Poppins, sans-serif" font-size="16" font-weight="700" fill="#1a1a2e">TOTAL</text>
  <text x="746" y="{{ 282 + count($invoice['items']) * 34 }}" font-family="Poppins, sans-serif" font-size="16" font-weight="700" fill="#1a1a2e" text-anchor="end">${{ number_format($invoice['total'], 2) }}</text>
</x-folio-page>

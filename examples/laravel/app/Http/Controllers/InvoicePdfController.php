<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Folio\Laravel\Facades\Folio;

class InvoicePdfController extends Controller
{
    public function download(string $id)
    {
        // Your Eloquent model here; plain array keeps the example runnable.
        $invoice = [
            'number' => 'INV-' . $id,
            'date' => now()->format('F j, Y'),
            'customer' => 'Amara Nkemelu',
            'items' => [
                ['desc' => 'Design retainer — October', 'qty' => 1, 'price' => 1200.00],
                ['desc' => 'Print production (250 pcs)', 'qty' => 250, 'price' => 2.40],
            ],
        ];
        $invoice['total'] = array_sum(array_map(fn ($i) => $i['qty'] * $i['price'], $invoice['items']));

        $doc = Folio::fromBlade('invoice.show', ['invoice' => $invoice], ['title' => $invoice['number']]);

        return response()->folio($doc, strtolower($invoice['number']) . '.pdf');
    }
}

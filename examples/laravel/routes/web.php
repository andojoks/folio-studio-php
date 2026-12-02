<?php

declare(strict_types=1);

use App\Http\Controllers\InvoicePdfController;
use Illuminate\Support\Facades\Route;

Route::get('/invoices/{id}/pdf', [InvoicePdfController::class, 'download']);

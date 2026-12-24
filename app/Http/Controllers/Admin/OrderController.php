<?php

namespace App\Http\Controllers\Admin;

use App\Core\Models\Order;
use App\Http\Controllers\Controller;
use App\Services\Orders\OrderReceiptPdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class OrderController extends Controller
{
    /**
     * Download order receipt as PDF
     */
    public function downloadPdf(Order $order, OrderReceiptPdf $receipt): Response
    {
        // Check permission
        if (!Gate::forUser(auth()->guard('admin')->user())->allows('manage_orders')) {
            abort(403);
        }

        return $receipt->make($order)->download('order-' . $order->id . '-' . $order->pickup_code . '.pdf');
    }
}


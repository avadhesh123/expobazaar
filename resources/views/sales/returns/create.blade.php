@extends('layouts.app')
@section('title', 'Create Return')
@section('page-title', 'Create Return Order')

@php
    $cs = match(session('active_company')) { '2200' => '€', '2400' => '£', '2000' => '₹', default => '$' };
@endphp

@section('content')
<div style="display:flex;justify-content:space-between;margin-bottom:1rem;">
    <a href="{{ route('sales.orders') }}" style="font-size:.78rem;color:#1e40af;text-decoration:none;display:inline-flex;align-items:center;gap:.3rem;">
        <i class="fas fa-arrow-left"></i> Back to Orders
    </a>
    <a href="{{ route('sales.returns') }}" style="font-size:.78rem;color:#1e40af;text-decoration:none;display:inline-flex;align-items:center;gap:.3rem;">
        Go to Order Returns <i class="fas fa-arrow-right"></i>
    </a>
</div>
{{-- Order Lookup --}}
<!-- <div class="card" style="margin-bottom:1.25rem;">
    <div class="card-header">
        <h3><i class="fas fa-search" style="margin-right:.5rem;color:#1e40af;"></i> Find Order</h3>
    </div>
    <div class="card-body" style="padding:.75rem 1.25rem;">
        <div style="display:flex;gap:.5rem;align-items:flex-end;">
            <div style="flex:1;max-width:350px;">
                <label style="font-size:.72rem;font-weight:600;color:#64748b;display:block;margin-bottom:.25rem;">Order # or PO #</label>
                <input type="text" id="orderSearch" placeholder="e.g. ORD-2100-000055 or PO number..."
                    value="{{ $order?->order_number ?? request('order_number', '') }}"
                    style="width:100%;padding:.45rem .6rem;border:1.5px solid #d1d5db;border-radius:8px;font-size:.85rem;font-family:monospace;">
            </div>
            <button type="button" onclick="lookupOrder()" class="btn btn-primary btn-sm" id="lookupBtn">
                <i class="fas fa-search" style="margin-right:.2rem;"></i> Find
            </button>
        </div>
        <div id="lookupError" style="display:none;margin-top:.4rem;font-size:.78rem;color:#dc2626;">
            <i class="fas fa-exclamation-circle"></i> <span id="lookupErrorText"></span>
        </div>
    </div>
</div> -->

{{-- Order Not Found --}}
@if(request('order_number') && !$order)
<div style="padding:1.5rem;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;margin-bottom:1rem;text-align:center;">
    <i class="fas fa-exclamation-circle" style="color:#dc2626;font-size:1.5rem;display:block;margin-bottom:.3rem;"></i>
    <div style="font-size:.85rem;font-weight:700;color:#dc2626;">Order not found</div>
    <div style="font-size:.75rem;color:#991b1b;margin-top:.2rem;">The order does not exist or does not belong to the active company.</div>
</div>
@endif
 
@if(request('order_number') && $allReturned)
<div style="padding:1.5rem;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;margin-bottom:1rem;text-align:center;">
    <i class="fas fa-exclamation-circle" style="color:#dc2626;font-size:1.5rem;display:block;margin-bottom:.3rem;"></i>
    <div style="font-size:.85rem;font-weight:700;color:#dc2626;">Order is fully returned.</div>
    <div style="font-size:.75rem;color:#991b1b;margin-top:.2rem;">The order does not exist or does not belong to the active company.</div>
</div>
@endif

{{-- Return Form (hidden until order found) --}}
<div id="returnFormWrapper" style="display:{{ $order ? 'block' : 'none' }};">
    <form method="POST" action="{{ route('sales.returns.store') }}" id="returnForm">
        @csrf
        <input type="hidden" name="order_id" id="orderId" value="{{ $order?->id ?? '' }}">

        {{-- Order Info --}}
        <div class="card" style="margin-bottom:1rem;">
            <div class="card-header" style="background:#eff6ff;">
                <h3><i class="fas fa-receipt" style="margin-right:.4rem;color:#1e40af;"></i> Order Details</h3>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:.5rem;padding:.75rem 1.25rem;background:#f8fafc;border-bottom:1px solid #e2e8f0;">
                <div><span style="font-size:.6rem;color:#94a3b8;display:block;">Order #</span><strong id="infoOrderNum" style="font-size:.85rem;font-family:monospace;">{{ $order?->order_number ?? '' }}</strong></div>
                <div><span style="font-size:.6rem;color:#94a3b8;display:block;">Date</span><strong id="infoDate" style="font-size:.82rem;">{{ $order?->order_date?->format('d M Y') ?? '' }}</strong></div>
                <div><span style="font-size:.6rem;color:#94a3b8;display:block;">Channel</span><strong id="infoChannel" style="font-size:.82rem;">{{ $order?->salesChannel?->name ?? '' }}</strong></div>
                <div><span style="font-size:.6rem;color:#94a3b8;display:block;">Customer</span><strong id="infoCustomer" style="font-size:.82rem;">{{ $order?->customer_name ?? '' }}</strong></div>
                <div><span style="font-size:.6rem;color:#94a3b8;display:block;">Status</span><strong id="infoStatus" style="font-size:.82rem;">{{ ucfirst($order?->status ?? '') }}</strong></div>
                <div><span style="font-size:.6rem;color:#94a3b8;display:block;">Total</span><strong id="infoTotal" style="font-size:.82rem;color:#166534;">{{ $order ? $cs . number_format($order->total_amount, 2) : '' }}</strong></div>
            </div>
        </div>

        {{-- Return Items --}}
        <div class="card" style="margin-bottom:1rem;">
            <div class="card-header">
                <h3><i class="fas fa-undo-alt" style="margin-right:.4rem;color:#dc2626;"></i> Select Items to Return</h3>
            </div>
            <div class="card-body" style="padding:0;overflow-x:auto;">
                <table class="data-table" style="font-size:.78rem;margin:0;">
                    <thead>
                        <tr style="background:#f0f4f8;">
                            <th style="width:30px;text-align:center;">
                                <input type="checkbox" id="selectAll" onchange="toggleAllItems(this)" style="accent-color:#dc2626;">
                            </th>
                            <th>SKU</th>
                            <th>Product</th>
                            <th style="text-align:center;">Ordered</th>
                            <th style="text-align:center;">Shipped</th>
                            <th style="text-align:center;">Already Returned</th>
                            <th style="text-align:center;">Returnable</th>
                            <th style="text-align:center;min-width:80px;">Return Qty</th>
                            <th style="min-width:100px;">Condition</th>
                        </tr>
                    </thead>
                    <tbody id="itemsBody">
                        @if($order && $order->items)
                        @foreach($order->items as $idx => $item)
                        @php
                            $shipped = intval($item->shipped_qty > 0 ? $item->shipped_qty : $item->quantity);
                            $returned = intval($item->returned_qty ?? 0);
                            $returnable = $shipped - $returned;
                        @endphp
                        <tr id="itemRow{{ $idx }}" style="{{ $returnable <= 0 ? 'opacity:.4;' : '' }}">
                            <td style="text-align:center;">
                                <input type="checkbox" class="item-check" data-idx="{{ $idx }}" {{ $returnable <= 0 ? 'disabled' : '' }}
                                    onchange="toggleItemRow({{ $idx }})" style="accent-color:#dc2626;">
                            </td>
                            <td style="font-family:monospace;font-weight:600;">{{ $item->sku ?? $item->product->sku ?? '—' }}</td>
                            <td style="font-size:.75rem;">{{ \Str::limit($item->product->name ?? '—', 30) }}</td>
                            <td style="text-align:center;">{{ $item->quantity }}</td>
                            <td style="text-align:center;font-weight:600;">{{ $shipped }}</td>
                            <td style="text-align:center;color:{{ $returned > 0 ? '#dc2626' : '#94a3b8' }};">{{ $returned }}</td>
                            <td style="text-align:center;font-weight:700;color:{{ $returnable > 0 ? '#166534' : '#dc2626' }};">{{ $returnable }}</td>
                            <td style="text-align:center;">
                                <input type="hidden" name="items[{{ $idx }}][product_id]" value="{{ $item->product_id }}">
                                <input type="number" name="items[{{ $idx }}][return_qty]" id="returnQty{{ $idx }}"
                                    min="0" max="{{ $returnable }}" value="0" {{ $returnable <= 0 ? 'disabled' : '' }}
                                    style="width:65px;padding:.3rem .4rem;border:1.5px solid #d1d5db;border-radius:6px;font-size:.82rem;text-align:center;font-family:monospace;"
                                    onchange="validateQty(this, {{ $returnable }})">
                            </td>
                            <td>
                                <select name="items[{{ $idx }}][condition_status]" {{ $returnable <= 0 ? 'disabled' : '' }}
                                    style="padding:.3rem .4rem;border:1px solid #d1d5db;border-radius:6px;font-size:.78rem;width:100%;">
                                    <option value="good">Good</option>
                                    <option value="damaged">Damaged</option>
                                    <option value="defective">Defective</option>
                                    <option value="unsellable">Unsellable</option>
                                </select>
                            </td>
                        </tr>
                        @endforeach
                        @endif
                    </tbody>
                </table>
            </div>
        </div>

        {{-- Return Details --}}
        <div class="card" style="margin-bottom:1rem;">
            <div class="card-header">
                <h3><i class="fas fa-clipboard-list" style="margin-right:.4rem;color:#e8a838;"></i> Return Details</h3>
            </div>
            <div class="card-body">
                <div style="display:grid;grid-template-columns:1fr 1fr 1fr 1fr;gap:.75rem;">
                    <div>
                        <label style="font-size:.72rem;font-weight:600;color:#374151;display:block;margin-bottom:.25rem;">Reason <span style="color:#dc2626;">*</span></label>
                        <select name="reason" required style="width:100%;padding:.45rem .6rem;border:1.5px solid #d1d5db;border-radius:8px;font-size:.85rem;">
                            <option value="">Select reason...</option>
                            <option value="damaged">Damaged</option>
                            <option value="wrong_item">Wrong Item</option>
                            <option value="missing_item">Missing Item</option>
                            <option value="quality_issue">Quality Issue</option>
                            <option value="customer_request">Customer Request</option>
                            <option value="short_shipment">Short Shipment</option>
                            <option value="other">Other</option>
                        </select>
                    </div>
                    <div>
                        <label style="font-size:.72rem;font-weight:600;color:#374151;display:block;margin-bottom:.25rem;">Return Date</label>
                        <input type="date" name="return_date" value="{{ date('Y-m-d') }}"
                            style="width:100%;padding:.45rem .6rem;border:1.5px solid #d1d5db;border-radius:8px;font-size:.85rem;">
                    </div>
                    <div>
                        <label style="font-size:.72rem;font-weight:600;color:#374151;display:block;margin-bottom:.25rem;">Stock Type</label>
                        <select name="stock_type" class="w-full border border-gray-300 rounded px-2 py-1.5 text-sm">
                            <option value="restock">Restock</option>
                            <option value="dispose">Dispose</option>
                        </select>
                    </div>
                    <div>
                        <label style="font-size:.72rem;font-weight:600;color:#374151;display:block;margin-bottom:.25rem;">Return to Warehouse</label>
                        <select name="warehouse_id" style="width:100%;padding:.45rem .6rem;border:1.5px solid #d1d5db;border-radius:8px;font-size:.85rem;">
                            <option value="">Same as order</option>
                            @foreach($warehouses as $wh)
                            <option value="{{ $wh->id }}" {{ ($order && $order->warehouse_id == $wh->id) ? 'selected' : '' }}>{{ $wh->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div style="display:grid;grid-template-columns:1fr 1fr;gap:.75rem;margin-top:.75rem;">
                    <div>
                        <label style="font-size:.72rem;font-weight:600;color:#374151;display:block;margin-bottom:.25rem;">Tracking ID</label>
                        <input type="text" name="tracking_id" placeholder="Return shipment tracking..."
                            style="width:100%;padding:.45rem .6rem;border:1.5px solid #d1d5db;border-radius:8px;font-size:.85rem;">
                    </div>
                    <div>
                        <label style="font-size:.72rem;font-weight:600;color:#374151;display:block;margin-bottom:.25rem;">Carrier</label>
                        <input type="text" name="carrier" placeholder="e.g. FedEx, DHL..."
                            style="width:100%;padding:.45rem .6rem;border:1.5px solid #d1d5db;border-radius:8px;font-size:.85rem;">
                    </div>
                </div>

                <div style="margin-top:.75rem;">
                    <label style="font-size:.72rem;font-weight:600;color:#374151;display:block;margin-bottom:.25rem;">Notes / Reason Details</label>
                    <textarea name="reason_detail" rows="3" placeholder="Describe the reason for return in detail..."
                        style="width:100%;padding:.5rem .6rem;border:1.5px solid #d1d5db;border-radius:8px;font-size:.85rem;font-family:inherit;resize:vertical;"></textarea>
                </div>
            </div>
        </div>

        {{-- Submit --}}
        <div style="display:flex;justify-content:flex-end;gap:.5rem;">
            <a href="{{ route('sales.orders') }}" class="btn btn-outline">Cancel</a>
            <button type="submit" class="btn btn-primary" id="submitBtn" style="background:#dc2626;border-color:#dc2626;"
                onclick="return validateReturn()">
                <i class="fas fa-undo-alt" style="margin-right:.3rem;"></i> Create Return
            </button>
        </div>
    </form>
</div>

@push('scripts')
<script>
function lookupOrder() {
    var q = document.getElementById('orderSearch').value.trim();
    if (!q) return;

    document.getElementById('lookupBtn').disabled = true;
    document.getElementById('lookupError').style.display = 'none';

    fetch('{{ route("sales.returns.create") }}?lookup_order=' + encodeURIComponent(q), {
        headers: {'X-Requested-With': 'XMLHttpRequest'}
    })
    .then(r => r.json())
    .then(data => {
        document.getElementById('lookupBtn').disabled = false;

        if (!data.found) {
            document.getElementById('lookupError').style.display = 'block';
            document.getElementById('lookupErrorText').textContent = 'Order not found.';
            return;
        }

        document.getElementById('orderId').value = data.order_id;
        document.getElementById('infoOrderNum').textContent = data.order_number;
        document.getElementById('infoDate').textContent = data.date;
        document.getElementById('infoChannel').textContent = data.channel;
        document.getElementById('infoCustomer').textContent = data.customer;
        document.getElementById('infoStatus').textContent = data.status;
        document.getElementById('infoTotal').textContent = '{{ $cs }}' + parseFloat(data.total).toFixed(2);

        // Build items table
        var html = '';
        data.items.forEach(function(item, idx) {
            var returnable = item.shipped_qty - (item.returned_qty || 0);
            var disabled = returnable <= 0 ? 'disabled' : '';
            var opacity = returnable <= 0 ? 'opacity:.4;' : '';

            html += '<tr style="' + opacity + '">' +
                '<td style="text-align:center;"><input type="checkbox" class="item-check" data-idx="' + idx + '" ' + disabled + ' onchange="toggleItemRow(' + idx + ')" style="accent-color:#dc2626;"></td>' +
                '<td style="font-family:monospace;font-weight:600;">' + item.sku + '</td>' +
                '<td style="font-size:.75rem;">' + (item.name || '—').substring(0, 30) + '</td>' +
                '<td style="text-align:center;">' + item.quantity + '</td>' +
                '<td style="text-align:center;font-weight:600;">' + item.shipped_qty + '</td>' +
                '<td style="text-align:center;color:' + ((item.returned_qty || 0) > 0 ? '#dc2626' : '#94a3b8') + ';">' + (item.returned_qty || 0) + '</td>' +
                '<td style="text-align:center;font-weight:700;color:' + (returnable > 0 ? '#166534' : '#dc2626') + ';">' + returnable + '</td>' +
                '<td style="text-align:center;">' +
                    '<input type="hidden" name="items[' + idx + '][product_id]" value="' + item.product_id + '">' +
                    '<input type="number" name="items[' + idx + '][return_qty]" id="returnQty' + idx + '" min="0" max="' + returnable + '" value="0" ' + disabled + ' style="width:65px;padding:.3rem .4rem;border:1.5px solid #d1d5db;border-radius:6px;font-size:.82rem;text-align:center;font-family:monospace;" onchange="validateQty(this,' + returnable + ')">' +
                '</td>' +
                '<td><select name="items[' + idx + '][condition_status]" ' + disabled + ' style="padding:.3rem .4rem;border:1px solid #d1d5db;border-radius:6px;font-size:.78rem;width:100%;">' +
                    '<option value="good">Good</option><option value="damaged">Damaged</option><option value="defective">Defective</option><option value="unsellable">Unsellable</option>' +
                '</select></td></tr>';
        });

        document.getElementById('itemsBody').innerHTML = html;
        document.getElementById('returnFormWrapper').style.display = 'block';
    })
    .catch(function() {
        document.getElementById('lookupBtn').disabled = false;
        document.getElementById('lookupError').style.display = 'block';
        document.getElementById('lookupErrorText').textContent = 'Failed to lookup order.';
    });
}

function toggleAllItems(el) {
    document.querySelectorAll('.item-check:not(:disabled)').forEach(function(cb) {
        cb.checked = el.checked;
        toggleItemRow(parseInt(cb.dataset.idx));
    });
}

function toggleItemRow(idx) {
    var cb = document.querySelector('.item-check[data-idx="' + idx + '"]');
    var input = document.getElementById('returnQty' + idx);
    if (!input) return;

    if (cb && cb.checked) {
        var max = parseInt(input.max) || 0;
        input.value = max;
        input.style.borderColor = '#dc2626';
    } else {
        input.value = 0;
        input.style.borderColor = '#d1d5db';
    }
}

function validateQty(input, max) {
    var val = parseInt(input.value) || 0;
    if (val > max) { input.value = max; alert('Max returnable: ' + max); }
    if (val < 0) input.value = 0;
}

// Auto-lookup if order_number in URL
document.addEventListener('DOMContentLoaded', function() {
    var search = document.getElementById('orderSearch');
    if (search.value && !document.getElementById('orderId').value) {
        lookupOrder();
    }
});

// Enter key triggers lookup
document.getElementById('orderSearch').addEventListener('keydown', function(e) {
    if (e.key === 'Enter') { e.preventDefault(); lookupOrder(); }
});

function validateReturn() {
    var hasItems = false;
    document.querySelectorAll('[name*="[return_qty]"]').forEach(function(input) {
        if (parseInt(input.value) > 0) hasItems = true;
    });

    if (!hasItems) {
        alert('Please select at least one item and enter return quantity.');
        return false;
    }

    var reason = document.querySelector('[name="reason"]').value;
    if (!reason) {
        alert('Please select a return reason.');
        return false;
    }

    return confirm('Create return for selected items?');
}
</script>
@endpush
@endsection
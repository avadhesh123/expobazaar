@extends('layouts.app')
@section('title', 'Dropship Inventory')
@section('page-title', 'Dropship Inventory')

@section('content')
{{-- Tab Navigation --}}
<div style="display:flex;gap:0;margin-bottom:1.25rem;border-bottom:2px solid #e2e8f0;">
    <a href="{{ route('hod.dropship') }}" style="padding:.5rem 1.2rem;font-size:.82rem;font-weight:600;color:#64748b;text-decoration:none;border-bottom:2px solid transparent;margin-bottom:-2px;">
        <i class="fas fa-upload" style="margin-right:.4rem;"></i> Upload
    </a>
     
    <a href="{{ route('hod.dropship.inventory') }}" style="padding:.5rem 1.2rem;font-size:.82rem;font-weight:700;color:#1e40af;text-decoration:none;border-bottom:2px solid #1e40af;margin-bottom:-2px;">
        <i class="fas fa-warehouse" style="margin-right:.4rem;"></i> Inventory
    </a>
</div>

{{-- Filters --}}
<div class="card" style="margin-bottom:1.25rem;">
    <div class="card-body" style="padding:.75rem 1rem;">
        <form method="GET" action="{{ route('hod.dropship.inventory') }}">
            <div style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:flex-end;">
                <div style="flex:1;min-width:200px;">
                    <label style="font-size:.7rem;font-weight:600;color:#64748b;display:block;margin-bottom:.25rem;">Search</label>
                    <input type="text" name="search" value="{{ request('search') }}" placeholder="SKU or product name..." style="width:100%;padding:.4rem .6rem;border:1px solid #d1d5db;border-radius:8px;font-size:.82rem;">
                </div>
                <div style="min-width:160px;">
                    <label style="font-size:.7rem;font-weight:600;color:#64748b;display:block;margin-bottom:.25rem;">Vendor</label>
                    <select name="vendor_id" style="padding:.4rem .5rem;border:1px solid #d1d5db;border-radius:8px;font-size:.82rem;width:100%;">
                        <option value="">All Vendors</option>
                        @foreach($vendors as $v)
                        <option value="{{ $v->id }}" {{ request('vendor_id') == $v->id ? 'selected' : '' }}>{{ $v->company_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div style="min-width:140px;">
                    <label style="font-size:.7rem;font-weight:600;color:#64748b;display:block;margin-bottom:.25rem;">Warehouse</label>
                    <select name="warehouse_id" style="padding:.4rem .5rem;border:1px solid #d1d5db;border-radius:8px;font-size:.82rem;width:100%;">
                        <option value="">All Warehouses</option>
                        @foreach($warehouses as $wh)
                        <option value="{{ $wh->id }}" {{ request('warehouse_id') == $wh->id ? 'selected' : '' }}>{{ $wh->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div style="min-width:120px;">
                    <label style="font-size:.7rem;font-weight:600;color:#64748b;display:block;margin-bottom:.25rem;">Stock Status</label>
                    <select name="stock_status" style="padding:.4rem .5rem;border:1px solid #d1d5db;border-radius:8px;font-size:.82rem;width:100%;">
                        <option value="">All</option>
                        <option value="in_stock" {{ request('stock_status') == 'in_stock' ? 'selected' : '' }}>In Stock</option>
                        <option value="out_of_stock" {{ request('stock_status') == 'out_of_stock' ? 'selected' : '' }}>Out of Stock</option>
                    </select>
                </div>
                <div style="display:flex;gap:.4rem;">
                    <button type="submit" class="btn btn-primary btn-sm" style="padding:.4rem .8rem;"><i class="fas fa-filter" style="margin-right:.3rem;"></i> Filter</button>
                    <a href="{{ route('hod.dropship.inventory') }}" class="btn btn-outline btn-sm" style="padding:.4rem .6rem;" title="Clear filters"><i class="fas fa-times"></i></a>
                </div>
            </div>
        </form>
    </div>
</div>

{{-- Inventory Table --}}
<div class="card">
    <div class="card-header">
        <h3><i class="fas fa-warehouse" style="margin-right:.5rem;color:#16a34a;"></i> Dropship Inventory</h3>
        <div style="display:flex;gap:.4rem;align-items:center;">
            <span style="font-size:.78rem;color:#64748b;">{{ $inventory->total() }} records</span>
            <a href="{{ route('hod.dropship.download.inventory') }}{{ request('warehouse_id') ? '?warehouse_id='.request('warehouse_id') : '' }}" class="btn btn-outline btn-sm" style="border-color:#16a34a;color:#16a34a;"><i class="fas fa-download"></i> Export CSV</a>
        </div>
    </div>
    <div class="card-body" style="padding:0;overflow-x:auto;">
        <table class="data-table" style="font-size:.78rem;">
            <thead>
                <tr style="background:#f0f4f8;">
                    <th>#</th>
                    <th>SKU</th>
                    <th>Product Name</th>
                    <th>Vendor</th>
                    <th>Warehouse</th>
                    <th style="text-align:center;">Quantity</th>
                    <th style="text-align:center;">Reserved</th>
                    <th style="text-align:center;">Available</th>
                    <th>Status</th>
                    <th>Received</th>
                </tr>
            </thead>
            <tbody>
                @forelse($inventory as $inv)
                <tr>
                    <td style="color:#94a3b8;font-size:.72rem;">{{ $inventory->firstItem() + $loop->index }}</td>
                    <td style="font-family:monospace;font-weight:700;">{{ $inv->product->sku ?? '—' }}</td>
                    <td>{{ Str::limit($inv->product->name ?? '—', 35) }}</td>
                    <td style="font-size:.72rem;">{{ $inv->product->vendor->company_name ?? '—' }}</td>
                    <td style="font-size:.72rem;">{{ $inv->warehouse->name ?? '—' }}</td>
                    <td style="text-align:center;font-family:monospace;font-weight:600;">{{ number_format($inv->quantity) }}</td>
                    <td style="text-align:center;font-family:monospace;color:#e8a838;">{{ number_format($inv->reserved_quantity) }}</td>
                    <td style="text-align:center;font-family:monospace;font-weight:700;{{ $inv->available_quantity > 0 ? 'color:#16a34a' : 'color:#dc2626' }}">{{ number_format($inv->available_quantity) }}</td>
                    <td>
                        @if($inv->available_quantity > 0)
                        <span style="padding:2px 8px;border-radius:9999px;font-size:.68rem;font-weight:600;background:#f0fdf4;color:#16a34a;border:1px solid #bbf7d0;">In Stock</span>
                        @else
                        <span style="padding:2px 8px;border-radius:9999px;font-size:.68rem;font-weight:600;background:#fef2f2;color:#dc2626;border:1px solid #fca5a5;">Out of Stock</span>
                        @endif
                    </td>
                    <td style="font-size:.72rem;">{{ $inv->received_date?->format('d M Y') ?? '—' }}</td>
                </tr>
                @empty
                <tr>
                    <td colspan="10" style="text-align:center;padding:2rem;color:#94a3b8;">No inventory records found.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($inventory->hasPages())<div style="padding:1rem 1.4rem;border-top:1px solid #e8ecf1;">{{ $inventory->links('pagination::tailwind') }}</div>@endif
</div>
@endsection
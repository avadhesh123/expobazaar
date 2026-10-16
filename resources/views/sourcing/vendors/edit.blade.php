@extends('layouts.app')
@section('title', 'Edit Vendor – ' . $vendor->company_name)
@section('page-title', 'Edit Vendor Basic Information')

@section('content')
<div class="max-w-5xl mx-auto">

    <div class="flex justify-between items-center mb-4">
        <h2 class="text-xl font-bold text-gray-800">
            <i class="ri-edit-line"></i> Edit: {{ $vendor->company_name }}
            <span class="bg-gray-200 text-gray-700 text-xs font-medium px-2 py-1 rounded ml-2">{{ $vendor->vendor_code }}</span>
        </h2>
        <a href="{{ route('sourcing.vendors.show', $vendor) }}" class="text-sm text-gray-600 hover:text-gray-900 border border-gray-300 rounded px-3 py-1.5">
            <i class="ri-arrow-left-line"></i> Back to Vendor
        </a>
    </div>

    @if(session('error'))
        <div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded mb-4">{{ session('error') }}</div>
    @endif
    @if(session('success'))
        <div class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded mb-4">{{ session('success') }}</div>
    @endif

    <form action="{{ route('sourcing.vendors.update', $vendor) }}" method="POST">
        @csrf
        @method('PUT')

        {{-- ── Company Information ── --}}
        <div class="bg-white rounded-lg shadow-sm border mb-4">
            <div class="px-4 py-3 border-b bg-gray-50 rounded-t-lg">
                <h3 class="text-sm font-semibold text-gray-700"><i class="ri-building-line text-blue-600"></i> Company Information</h3>
            </div>
            <div class="p-4">
                <div class="grid grid-cols-1 md:grid-cols-12 gap-4">
                    <div class="md:col-span-6">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Company Name <span class="text-red-500">*</span></label>
                        <input type="text" name="company_name" class="w-full border border-gray-300 rounded px-3 py-1.5 text-sm focus:ring-blue-500 focus:border-blue-500 @error('company_name') border-red-500 @enderror"
                               value="{{ old('company_name', $vendor->company_name) }}" required>
                        @error('company_name') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div class="md:col-span-3">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Vendor Code</label>
                        <input type="text" class="w-full border border-gray-200 rounded px-3 py-1.5 text-sm bg-gray-100 cursor-not-allowed" value="{{ $vendor->vendor_code }}" disabled>
                    </div>
                    <div class="md:col-span-3">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Company Code</label>
                        <input type="text" class="w-full border border-gray-200 rounded px-3 py-1.5 text-sm bg-gray-100 cursor-not-allowed" value="{{ $vendor->company_code }}" disabled>
                    </div>
                    <div class="md:col-span-6">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Official Website</label>
                        <input type="text" name="official_website" class="w-full border border-gray-300 rounded px-3 py-1.5 text-sm focus:ring-blue-500 focus:border-blue-500"
                               value="{{ old('official_website', $vendor->official_website) }}" placeholder="https://">
                    </div>
                </div>
            </div>
        </div>

        {{-- ── Categories (Max 2) ── --}}
        <div class="bg-white rounded-lg shadow-sm border mb-4">
            <div class="px-4 py-3 border-b bg-gray-50 rounded-t-lg">
                <h3 class="text-sm font-semibold text-gray-700"><i class="ri-price-tag-3-line text-cyan-600"></i> Categories <span class="text-gray-400 font-normal">(Max 2)</span></h3>
            </div>
            <div class="p-4">
                @php
                    $selectedCats = old('categories', $vendor->categories->pluck('id')->toArray());
                @endphp
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Primary Category</label>
                        <select name="categories[]" class="w-full border border-gray-300 rounded px-3 py-1.5 text-sm focus:ring-blue-500 focus:border-blue-500">
                            <option value="">-- Select --</option>
                            @foreach($categories as $cat)
                                <option value="{{ $cat->id }}" {{ isset($selectedCats[0]) && $selectedCats[0] == $cat->id ? 'selected' : '' }}>
                                    {{ $cat->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Secondary Category <span class="text-gray-400 font-normal">(optional)</span></label>
                        <select name="categories[]" class="w-full border border-gray-300 rounded px-3 py-1.5 text-sm focus:ring-blue-500 focus:border-blue-500">
                            <option value="">-- None --</option>
                            @foreach($categories as $cat)
                                <option value="{{ $cat->id }}" {{ isset($selectedCats[1]) && $selectedCats[1] == $cat->id ? 'selected' : '' }}>
                                    {{ $cat->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>
                @error('categories') <p class="text-red-500 text-xs mt-2">{{ $message }}</p> @enderror
            </div>
        </div>

        {{-- ── Contact Information ── --}}
        <div class="bg-white rounded-lg shadow-sm border mb-4">
            <div class="px-4 py-3 border-b bg-gray-50 rounded-t-lg">
                <h3 class="text-sm font-semibold text-gray-700"><i class="ri-contacts-line text-green-600"></i> Contact Information</h3>
            </div>
            <div class="p-4">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Contact Person <span class="text-red-500">*</span></label>
                        <input type="text" name="contact_person" class="w-full border border-gray-300 rounded px-3 py-1.5 text-sm @error('contact_person') border-red-500 @enderror"
                               value="{{ old('contact_person', $vendor->contact_person) }}" required>
                        @error('contact_person') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Finance Contact Person</label>
                        <input type="text" name="finance_contact_person" class="w-full border border-gray-300 rounded px-3 py-1.5 text-sm"
                               value="{{ old('finance_contact_person', $vendor->finance_contact_person) }}">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Email <span class="text-red-500">*</span></label>
                        <input type="email" name="email" class="w-full border border-gray-300 rounded px-3 py-1.5 text-sm @error('email') border-red-500 @enderror"
                               value="{{ old('email', $vendor->email) }}" required>
                        @error('email') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Phone <span class="text-red-500">*</span></label>
                        <input type="text" name="phone" class="w-full border border-gray-300 rounded px-3 py-1.5 text-sm @error('phone') border-red-500 @enderror"
                               value="{{ old('phone', $vendor->phone) }}" required>
                        @error('phone') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Landline</label>
                        <input type="text" name="landline" class="w-full border border-gray-300 rounded px-3 py-1.5 text-sm"
                               value="{{ old('landline', $vendor->landline) }}">
                    </div>
                </div>
            </div>
        </div>

        {{-- ── Address ── --}}
        <div class="bg-white rounded-lg shadow-sm border mb-4">
            <div class="px-4 py-3 border-b bg-gray-50 rounded-t-lg">
                <h3 class="text-sm font-semibold text-gray-700"><i class="ri-map-pin-line text-orange-500"></i> Address</h3>
            </div>
            <div class="p-4">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Registered Address</label>
                        <input type="text" name="address" class="w-full border border-gray-300 rounded px-3 py-1.5 text-sm"
                               value="{{ old('address', $vendor->address) }}">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Street Address</label>
                        <input type="text" name="street_address" class="w-full border border-gray-300 rounded px-3 py-1.5 text-sm"
                               value="{{ old('street_address', $vendor->street_address) }}">
                    </div>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">City</label>
                        <input type="text" name="city" class="w-full border border-gray-300 rounded px-3 py-1.5 text-sm"
                               value="{{ old('city', $vendor->city) }}">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Province / State</label>
                        <input type="text" name="province_state" class="w-full border border-gray-300 rounded px-3 py-1.5 text-sm"
                               value="{{ old('province_state', $vendor->province_state) }}">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Pincode / ZIP</label>
                        <input type="text" name="pincode" class="w-full border border-gray-300 rounded px-3 py-1.5 text-sm"
                               value="{{ old('pincode', $vendor->pincode) }}">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Country</label>
                        <input type="text" name="country" class="w-full border border-gray-300 rounded px-3 py-1.5 text-sm"
                               value="{{ old('country', $vendor->country) }}">
                    </div>
                </div>
            </div>
        </div>

        

        

        {{-- ── Submit ── --}}
        <div class="flex justify-end gap-3 mb-6">
            <a href="{{ route('sourcing.vendors.show', $vendor) }}" class="px-4 py-2 text-sm text-gray-600 bg-gray-100 hover:bg-gray-200 rounded">Cancel</a>
            <button type="submit" class="px-4 py-2 text-sm text-white bg-blue-600 hover:bg-blue-700 rounded">
                <i class="ri-save-line"></i> Save Changes
            </button>
        </div>
    </form>
</div>
@endsection
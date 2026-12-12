{{-- resources/views/admin/production-orders/create.blade.php --}}

@extends('layouts.admin.base')

@section('title', 'Create Production Order')

@section('css')
    <link rel="stylesheet" href="{{ asset('vendor/select2/select2.min.css') }}">
    <style>
        .bom-preview {
            background: #f8fafc;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            padding: 1rem;
            margin-top: 1rem;
            display: none;
        }
        .bom-preview .material-item {
            display: flex;
            justify-content: space-between;
            padding: 0.5rem 0;
            border-bottom: 1px solid #e5e7eb;
            font-size: 0.9rem;
        }
        .bom-preview .material-item:last-child {
            border-bottom: none;
        }
        .bom-preview .material-item .material-name {
            font-weight: 500;
        }
        .bom-preview .material-item .material-qty {
            font-weight: 600;
        }
        .shortage-warning {
            background: #fef3c7;
            border: 1px solid #fcd34d;
            color: #92400e;
            padding: 0.75rem;
            border-radius: 6px;
            margin-top: 0.5rem;
        }
        .shortage-danger {
            background: #fecaca;
            border: 1px solid #f87171;
            color: #991b1b;
            padding: 0.75rem;
            border-radius: 6px;
            margin-top: 0.5rem;
        }
        .cost-summary-box {
            background: #f1f5f9;
            padding: 1rem;
            border-radius: 8px;
            margin-top: 1rem;
        }
        .cost-summary-box .cost-item {
            display: flex;
            justify-content: space-between;
            padding: 0.3rem 0;
        }
        .cost-summary-box .cost-total {
            border-top: 2px solid #e5e7eb;
            padding-top: 0.5rem;
            margin-top: 0.5rem;
            font-weight: 700;
            font-size: 1.1rem;
        }
        .sale-info-card {
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            border-radius: 8px;
            padding: 1rem;
            margin-top: 1rem;
            display: none;
        }
        .sale-info-card .sale-detail {
            display: flex;
            justify-content: space-between;
            padding: 0.25rem 0;
            font-size: 0.9rem;
        }
        .sale-info-card .sale-detail .label {
            color: #6b7280;
        }
        .sale-info-card .sale-detail .value {
            font-weight: 600;
        }
        .select2-container--default .select2-selection--single {
            height: 42px !important;
            border: 1.5px solid #e2e8f0 !important;
            border-radius: 8px !important;
            display: flex !important;
            align-items: center !important;
        }
        .select2-container--default .select2-selection--single .select2-selection__rendered {
            line-height: 42px !important;
            padding-left: 0.75rem !important;
            color: #1e293b !important;
        }
        .select2-container--default .select2-selection--single .select2-selection__arrow {
            height: 40px !important;
        }
        .status-badge {
            padding: 2px 10px;
            border-radius: 20px;
            font-size: 0.7rem;
            font-weight: 600;
        }
        .status-badge.confirmed {
            background: #dbeafe;
            color: #1e40af;
        }
        .status-badge.delivered {
            background: #d1fae5;
            color: #065f46;
        }
        .status-badge.shipped {
            background: #fef3c7;
            color: #92400e;
        }
        .currency-badge {
            display: inline-block;
            font-size: 0.6rem;
            font-weight: 700;
            padding: 0.1rem 0.4rem;
            border-radius: 4px;
        }
        .currency-badge.afn {
            background: #fef3c7;
            color: #92400e;
        }
        .currency-badge.usd {
            background: #d1fae5;
            color: #065f46;
        }
    </style>
@endsection

@section('content')
    <div class="container-fluid px-3 px-md-4">
        <div class="page-header">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                <div>
                    <h1>
                        <i class="bi bi-plus-circle me-2"></i>
                        Create Production <span class="accent">{{ __('ui.order') }}</span>
                    </h1>
                    <p class="subtitle">
                        <i class="bi bi-boxes me-1"></i>
                        Create a new production order from a Sales Order
                    </p>
                </div>
                <div>
                    <a href="{{ route('production-orders.index') }}" class="btn btn-light">
                        <i class="bi bi-arrow-left me-1"></i> Back to List
                    </a>
                </div>
            </div>
        </div>

        <div class="table-card">
            <div class="card-header-custom">
                <h6 class="mb-0">
                    <i class="bi bi-info-circle me-2"></i> Production Order Information
                </h6>
            </div>
            <div class="p-4">
                <form action="{{ route('production-orders.store') }}" method="POST" id="productionOrderForm">
                    @csrf
                    <input type="hidden" name="production_plan" value="1">

                    <div class="row g-3">
                        {{-- ─── SALE ORDER SELECTION ─── --}}
                        <div class="col-md-6">
                            <label class="form-label">Select Sale Order <span class="text-danger">*</span></label>
                            <select class="form-select select2-sale @error('sale_id') is-invalid @enderror"
                                    name="sale_id" id="sale_id" required>
                                <option value="">Select a Sale Order...</option>
                                @foreach($availableSales as $sale)
                                    <option value="{{ $sale->id }}" @selected((int) old('sale_id', $prefilledSaleId) === (int) $sale->id)>
                                        #{{ $sale->sale_no }} - {{ $sale->customer->name ?? 'N/A' }}
                                        ({{ $sale->currency->code ?? 'AFN' }})
                                    </option>
                                @endforeach
                            </select>
                            <small class="text-muted">
                                <i class="bi bi-info-circle me-1"></i>
                                Select a confirmed sale. A one-line sale with an approved BOM is filled automatically.
                            </small>
                            @error('sale_id')
                            <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        {{-- ─── PRODUCT (Auto-filled from Sale) ─── --}}
                        <div class="col-md-6">
                            <label class="form-label">Product to Produce <span class="text-danger">*</span></label>
                            <select class="form-select select2-product @error('product_id') is-invalid @enderror"
                                    name="product_id_display" id="product_id" required disabled>
                                <option value="">{{ __('ui.select_sale_order_first') }}</option>
                            </select>
                            {{-- ─── FIX: Hidden input for product_id ─── --}}
                            <input type="hidden" name="product_id" id="product_id_hidden" value="">
                            @error('product_id')
                            <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        {{-- ─── BOM (Auto-filled from Product) ─── --}}
                        <div class="col-md-6">
                            <label class="form-label">{{ __('ui.bom') }} <span class="text-danger">*</span></label>
                            <select class="form-select select2-bom @error('bom_id') is-invalid @enderror"
                                    name="bom_id_display" id="bom_id" required disabled>
                                <option value="">{{ __('ui.select_sale_order_first') }}</option>
                            </select>
                            {{-- ─── FIX: Hidden input for bom_id ─── --}}
                            <input type="hidden" name="bom_id" id="bom_id_hidden" value="">
                            @error('bom_id')
                            <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>


                        {{-- ─── QUANTITY (Auto-filled from Sale) ─── --}}
                        <div class="col-md-3">
                            <label class="form-label">Quantity to Produce <span class="text-danger">*</span></label>
                            <input type="number" class="form-control @error('quantity_ordered') is-invalid @enderror"
                                   name="quantity_ordered" id="quantity_ordered"
                                   value="{{ old('quantity_ordered', 1) }}" min="1" step="1" required readonly>
                            @error('quantity_ordered')
                            <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        {{-- ─── CURRENCY DISPLAY ─── --}}
                        <div class="col-md-3">
                            <label class="form-label">{{ __('ui.currency') }}</label>
                            <div class="form-control" style="background: #f8fafc; font-weight: 600;" id="currencyDisplay">
                                <i class="bi bi-currency-exchange me-1"></i>
                                <span id="currencyCodeDisplay">AFN</span>
                                <span class="badge bg-secondary ms-1" id="exchangeRateDisplay">1 USD = 66 AFN</span>
                            </div>
                        </div>

                        {{-- ─── START DATE ─── --}}
                        <div class="col-md-3">
                            <label class="form-label">{{ __('ui.start_date') }} <span class="text-danger">*</span></label>
                            <input type="date" class="form-control @error('start_date') is-invalid @enderror"
                                   name="start_date" id="start_date"
                                   value="{{ old('start_date', date('Y-m-d')) }}" required>
                            @error('start_date')
                            <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <details class="col-12" @if($errors->has('notes')) open @endif>
                            <summary class="fw-semibold">Optional production notes</summary>
                            <label class="form-label mt-2" for="notes">{{ __('ui.notes') }}</label>
                            <textarea class="form-control @error('notes') is-invalid @enderror"
                                      name="notes" id="notes" rows="3"
                                      placeholder="{{ __('ui.production_order_notes') }}">{{ old('notes') }}</textarea>
                            @error('notes')
                            <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </details>
                    </div>

                    <div id="productionPlanningMessage" class="alert alert-danger mt-3" role="alert" hidden></div>

                    {{-- ─── BOM PREVIEW ─── --}}
                    <div id="bomPreview" class="bom-preview">
                        <h6 class="mb-2">
                            <i class="bi bi-list-ul me-2"></i> Review stock availability
                            <span id="bomName" class="badge bg-primary ms-2"></span>
                            <span class="badge currency-badge afn ms-1" id="bomCurrencyBadge">
                                <i class="bi bi-currency-exchange me-1"></i>
                                <span id="bomCurrencyCode">AFN</span>
                            </span>
                        </h6>
                        <div id="bomMaterials">
                            <!-- Will be populated via AJAX -->
                        </div>
                    <div id="bomSummary" class="cost-summary-box">
                        <div class="cost-item">
                            <span>Material Cost (incl. wastage):</span>
                            <span id="bomTotalCost" class="fw-semibold text-primary">؋0.00</span>
                        </div>
                        <div class="cost-item cost-total">
                            <span>Estimated Production Cost:</span>
                            <span id="bomTotalCostWithOverhead" class="fw-semibold text-primary">؋0.00</span>
                        </div>
                        <div class="cost-item">
                            <span>Estimated Cost per Unit:</span>
                            <span id="bomCostPerUnit" class="fw-semibold">؋0.00</span>
                        </div>
                        <div class="cost-item mt-2 pt-2 border-top">
                            <span>
                                Standard Work / Profit (<span id="bomWorkPercentage">40</span>%) — Commercial
                                <small class="d-block text-muted">Client standard profit component; not a production cost.</small>
                            </span>
                            <span id="bomWorkCost" class="fw-semibold text-success">؋0.00</span>
                        </div>
                        <div class="cost-item" id="bomPriceOverrideRow" style="display: none;">
                            <span>
                                Price Override — Commercial
                                <small class="d-block text-muted">Manual selling-price change added to or deducted from commercial profit.</small>
                            </span>
                            <span id="bomPriceOverride" class="fw-semibold">؋0.00</span>
                        </div>
                            <div id="bomShortageWarning" style="display: none;" class="shortage-warning mt-2">
                                <i class="bi bi-exclamation-triangle me-1"></i>
                                <span id="bomShortageMessage"></span>
                            </div>
                        </div>
                    </div>

                    <div class="mt-4 pt-3 border-top">
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary" id="submitBtn" disabled>
                                <i class="bi bi-check2 me-1"></i> Create Pending Job
                            </button>
                            <button type="button" class="btn btn-secondary" onclick="window.location.href='{{ route('production-orders.index') }}'">
                                <i class="bi bi-x-lg me-1"></i> {{ __('ui.cancel') }}
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@section('js')
    <script src="{{ asset('vendor/select2/select2.min.js') }}"></script>
    <script>
        $(document).ready(function() {
            const $sale = $('#sale_id');
            const $submit = $('#submitBtn');
            const $preview = $('#bomPreview');
            const $error = $('#productionPlanningMessage');
            const $materials = $('#bomMaterials');
            let request;

            $sale.select2({placeholder: 'Select a Sale Order...', allowClear: true, width: '100%'});

            function resetPlan() {
                $submit.prop('disabled', true);
                $preview.hide();
                $error.attr('hidden', true).text('');
                $('#product_id, #bom_id').empty().append(new Option(@json(__('ui.select_sale_order_first')), ''));
                $('#product_id_hidden, #bom_id_hidden').val('');
                $('#quantity_ordered').val('');
                $('#currencyCodeDisplay, #bomCurrencyCode, #exchangeRateDisplay').text('—');
            }

            const amount = (value, digits = 2) => Number(value || 0).toFixed(digits);

            function loadPlan() {
                if (request) request.abort();
                const saleId = $sale.val();
                resetPlan();
                if (!saleId) return;

                $preview.show();
                $materials.text('Checking approved recipe and stock…');
                $('#bomSummary').hide();
                $('#bomName').text('');

                request = $.ajax({
                    url: '{{ route("production-orders.materials") }}',
                    method: 'POST',
                    headers: {Accept: 'application/json'},
                    data: {
                        _token: '{{ csrf_token() }}',
                        sale_id: saleId,
                        production_plan: 1
                    }
                }).done(function (response) {
                    if ($sale.val() !== saleId) return;
                    const plan = response.plan;
                    const summary = response.summary || {};
                    const requirements = response.requirements || [];
                    if (!plan) return;

                    $('#product_id').empty().append(new Option(plan.product_name, plan.product_id, true, true));
                    $('#bom_id').empty().append(new Option(plan.bom_label, plan.bom_id, true, true));
                    $('#product_id_hidden').val(plan.product_id);
                    $('#bom_id_hidden').val(plan.bom_id);
                    $('#quantity_ordered').val(plan.quantity);
                    $('#currencyCodeDisplay, #bomCurrencyCode').text(plan.currency_code);
                    $('#exchangeRateDisplay').text('1 USD = ' + plan.exchange_rate + ' ' + plan.currency_code);
                    $('#bomName').text(plan.bom_label);

                    // The endpoint sends legacy AFN and USD views; never label an
                    // AFN figure with the symbol of a third currency.
                    const afn = plan.currency_code === 'AFN';
                    const code = afn ? 'afn' : 'usd';
                    const symbol = afn ? '؋' : '$';
                    const money = (value) => symbol + amount(value);
                    $('#bomCurrencyCode').text(afn ? 'AFN' : 'USD');
                    $('#bomCurrencyBadge').toggleClass('afn', afn).toggleClass('usd', !afn);
                    $materials.empty();

                    for (const material of requirements) {
                        const unit = material.unit || 'unit';
                        const shortage = Number(material.shortage || 0) > 0.000001;
                        const status = shortage ? 'Short' : 'Available';
                        $('<div>', {class: 'material-item'})
                            .append($('<span>', {class: 'material-name'}).text(material.material_name))
                            .append($('<span>', {class: 'material-qty'}).text(
                                amount(material.total_required, 4) + ' ' + unit + ' needed · '
                                + amount(material.available_stock, 4) + ' ' + unit + ' in stock · ' + status
                            )).appendTo($materials);
                    }

                    const missingBasis = requirements.some(material => material.roll_weight_missing === true);
                    $('#bomTotalCost').text(missingBasis ? 'Unavailable' : money(summary['material_cost_' + code]));
                    $('#bomTotalCostWithOverhead').text(missingBasis
                        ? 'Unavailable — valid roll/KG cost basis required'
                        : money(summary['total_cost_' + code]));
                    $('#bomCostPerUnit').text(missingBasis ? 'Unavailable' : money(summary['cost_per_unit_' + code]));
                    $('#bomWorkPercentage').text(amount(summary.work_percentage).replace(/\.00$/, ''));
                    $('#bomWorkCost').text(money(summary['standard_work_profit_' + code]));
                    $('#bomPriceOverrideRow').toggle(summary.has_manual_price_override === true);
                    $('#bomPriceOverride').text(money(summary['price_override_' + code]));

                    const hasWarning = response.has_shortage || missingBasis || !requirements.length;
                    $('#bomShortageWarning').toggle(hasWarning);
                    $('#bomShortageMessage').text(missingBasis
                        ? 'Confirm a paper roll batch with a valid weight before creating the job.'
                        : !requirements.length
                            ? 'No materials were found for this recipe. Review the BOM first.'
                            : 'You can save the pending job now. At Start Production, choose a run quantity supported by current stock.');
                    $('#bomSummary').show();
                    $submit.prop('disabled', missingBasis || !requirements.length);
                }).fail(function (xhr, status) {
                    if (status === 'abort' || $sale.val() !== saleId) return;
                    resetPlan();
                    $error.attr('hidden', false).text(xhr.responseJSON?.message || 'Unable to check this production plan.');
                });
            }

            $sale.on('change', loadPlan);
            if ($sale.val()) loadPlan();

            $('#productionOrderForm').on('submit', function (event) {
                if ($submit.prop('disabled') || !$('#product_id_hidden').val() || !$('#bom_id_hidden').val()) {
                    event.preventDefault();
                }
            });
        });
    </script>
@endsection

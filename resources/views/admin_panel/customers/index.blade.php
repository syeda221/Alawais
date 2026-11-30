@extends('admin_panel.layout.app')
@section('content')
<style>
    .btn-sm i.fa-toggle-on {
        color: green;
        font-size: 20px;
    }

    .btn-sm i.fa-toggle-off {
        color: gray;
        font-size: 20px;
    }
</style>

<div class="main-content">
    <div class="main-content-inner">
        <div class="container">
            <h3>Customer List</h3>
            <a href="{{ route('customers.inactive') }}" class="btn btn-secondary mb-3 float-end">View Inactive Customers</a>

            <a href="{{ route('customers.create') }}" class="btn btn-primary mb-3">+ Add New Customer</a>
            {{-- <a href="{{ route('customers.ledger') }}" class="btn btn-primary mb-3">Ledger</a> --}}
            {{-- <a href="{{ route('customer.payments') }}" class="btn btn-primary mb-3">payment</a> --}}

            @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
            @endif

            <table class="table table-bordered table-striped">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Customer ID</th>
                        <th>Name</th>
                        <th>Mobile</th>
                        <th>Zone</th>
                        <th>Dabit <br> Credit</th>
                        <th>Filer Type</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($customers as $customer)
                    <tr>
                        <td>{{ $customer->created_at->format('d M Y') }}</td>
                        <td>{{ $customer->customer_id }}</td>
                        <td>{{ $customer->customer_name }}</td>
                        <td>{{ $customer->mobile }}</td>
                        <td>{{ $customer->zone }}</td>
                        <td>
                            @if($customer->ledger)
                                @if($customer->ledger->closing_balance > 0)
                                    <span class="text-info">{{ number_format($customer->ledger->closing_balance, 2) }}</span>
                                @elseif($customer->ledger->closing_balance < 0)
                                    <span class="text-danger">{{ number_format(abs($customer->ledger->closing_balance), 2) }}</span>
                                @else
                                    <span>0.00</span>
                                @endif
                            @else
                                <span>0.00</span>
                            @endif
                        </td>
                        <td>{{ $customer->filer_type }}</td>
                        <td>{{ $customer->status }}</td>
                        <td>
                            <a href="{{ route('customers.edit', $customer->id) }}" class="btn btn-sm btn-warning">Edit</a>

                            <a href="{{ route('customers.toggleStatus', $customer->id) }}"
                                class="btn btn-sm {{ $customer->status === 'active' ? 'btn-dark' : 'btn-secondary' }}"
                                title="Toggle Status">
                                <i class="fa-solid {{ $customer->status === 'active' ? 'fa-toggle-on' : 'fa-toggle-off' }}"></i>
                            </a>

                            <button type="button"
                                class="btn btn-sm btn-info text-white btn-convert-dual"
                                title="Make Dual Party (Customer & Vendor)"
                                data-url="{{ route('customers.convertToDual', $customer->id) }}"
                                data-name="{{ $customer->customer_name }}">
                                <i class="fas fa-people-arrows"></i> Make Dual
                            </button>


                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
</div>
@endsection

@section('scripts')
<script>
    $(document).ready(function() {
        $(document).on('click', '.btn-convert-dual', function(e) {
            e.preventDefault();
            var url = $(this).data('url');
            var name = $(this).data('name') || 'this customer';

            Swal.fire({
                title: 'Convert to Dual Party?',
                html: 'Are you sure you want to convert <strong>' + name + '</strong> to <strong>Dual Party (Customer & Vendor)</strong>?<br><small class="text-muted">A linked vendor account will be created automatically.</small>',
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#0ea5e9',
                cancelButtonColor: '#6b7280',
                confirmButtonText: 'Yes, Convert!',
                cancelButtonText: 'Cancel',
                reverseButtons: true
            }).then(function(result) {
                if (result.isConfirmed) {
                    window.location.href = url;
                }
            });
        });
    });
</script>
@endsection
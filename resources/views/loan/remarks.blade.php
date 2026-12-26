@extends('layouts.app')
@section('content')

<header class="page-header">
    <h2>{{ __('table.remark') }}</h2>
</header>
@include('layouts.flash-message')

<div class="row" style="padding-top:40px;">
    <div class="col-lg-12 mb-3">
        <section class="card">
            <div class="card-body">
                <form action="{{ route('loan.remarks.store', $page) }}" method="POST" id="remark-page-form">
                    @csrf
                    @method('PUT')
                    <label for="remark_page_text">{{ __('table.remark') }} ({{ $page }} / {{ $totalPages }})</label>
                    <textarea class="form-control" id="remark_page_text" name="remark" style="height:65vh;" placeholder="Enter remarks here...">{{ $remark ?? '' }}</textarea>
                    <div class="text-end mt-2">
                        <button type="submit" class="btn btn-primary btn-sm">{{ __('table.save') }}</button>
                    </div>
                </form>

                <div class="d-flex justify-content-end mt-3">
                    <ul class="pagination mb-0">
                        <li class="page-item {{ $page <= 1 ? 'disabled' : '' }}">
                            <a class="page-link remark-page-link" href="{{ route('loan.remarks', max(1, $page - 1)) }}">Previous</a>
                        </li>
                        @for ($i = 1; $i <= $totalPages; $i++)
                            <li class="page-item {{ $i == $page ? 'active' : '' }}">
                                <a class="page-link remark-page-link" href="{{ route('loan.remarks', $i) }}">{{ $i }}</a>
                            </li>
                        @endfor
                        <li class="page-item {{ $page >= $totalPages ? 'disabled' : '' }}">
                            <a class="page-link remark-page-link" href="{{ route('loan.remarks', min($totalPages, $page + 1)) }}">Next</a>
                        </li>
                    </ul>
                </div>
            </div>
        </section>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var box = document.getElementById('remark_page_text');
    var original = box.value;
    var saving = false;

    document.getElementById('remark-page-form').addEventListener('submit', function () { saving = true; });

    // Ask before leaving this page with unsaved text
    document.querySelectorAll('.remark-page-link').forEach(function (a) {
        a.addEventListener('click', function (e) {
            if (a.parentElement.classList.contains('disabled')) { e.preventDefault(); return; }
            if (box.value !== original) {
                if (!confirm('This page has unsaved changes. Leave without saving?')) { e.preventDefault(); return; }
                saving = true; // already asked, don't ask again
            }
        });
    });

    window.addEventListener('beforeunload', function (e) {
        if (!saving && box.value !== original) { e.preventDefault(); e.returnValue = ''; }
    });
});
</script>
@endsection

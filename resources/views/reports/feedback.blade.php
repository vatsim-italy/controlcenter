@extends('layouts.app')

@section('title', 'Feedback')

@section('content')
    <div class="row">
        <div class="col-xl-12 col-md-12 mb-12">
            <livewire:feedback-table />
        </div>
    </div>
        <!-- Modal for previewing positive feedback -->
        <div class="modal fade" id="positiveFeedbackModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">Preview positive feedback</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body" id="positiveFeedbackModalBody">
                        <div class="text-center py-5">Loading preview…</div>
                    </div>
                    <div class="modal-footer">
                        <form id="positiveFeedbackModalForm" method="POST" action="{{ route('feedback.reply') }}">
                            @csrf
                            <input type="hidden" name="feedback" id="positiveFeedbackModalInput" value="">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                            <button type="submit" class="btn btn-success">Send reply</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>


@endsection

@section('js')
<script>
document.addEventListener('DOMContentLoaded', function(){
        var modalEl = document.getElementById('positiveFeedbackModal');
        var bsModal = new window.bootstrap.Modal(modalEl);

        var previewUrlTemplate = "{{ route('feedback.preview', ['feedback' => '__ID__']) }}";

        document.addEventListener('click', function(e){
                var btn = e.target.closest('.open-positive-feedback');
                if(!btn) return;
                e.preventDefault();

                var id = btn.getAttribute('data-feedback-id');
                var url = previewUrlTemplate.replace('__ID__', encodeURIComponent(id));

                // show loader
                document.getElementById('positiveFeedbackModalBody').innerHTML = '<div class="text-center py-5">Loading preview…</div>';
                document.getElementById('positiveFeedbackModalInput').value = id;
                bsModal.show();

                fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' }})
                        .then(function(res){ if(!res.ok) throw res; return res.json(); })
                        .then(function(data){
                                document.getElementById('positiveFeedbackModalBody').innerHTML = data.html || '<div class="text-danger">Preview failed</div>';
                        })
                        .catch(function(){
                                document.getElementById('positiveFeedbackModalBody').innerHTML = '<div class="text-danger">Preview failed</div>';
                        });
        });
});
</script>
@endsection

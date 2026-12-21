{{-- The request as a popup (the prototype's admin): request.js fills it when something asks with the "rq-open" window event
     (a row on the Requests list, "Open the oldest" on the Dashboard). Same body as the page. --}}
<dialog class="rqm" x-data="request({ pop: true })" @rq-open.window="show($event.detail)" @click="$event.target === $el && $el.close()" aria-label="Request">
    <div class="mhd">
        <b x-text="r?.ticket ?? ''"></b>
        @include('partials.request-stepper')
        <button class="rnd" type="button" @click="$el.closest('dialog').close()" aria-label="Close"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
    </div>
    @include('partials.request-body', ['page' => false])
</dialog>

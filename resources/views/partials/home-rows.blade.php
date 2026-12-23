{{--
    A row of the customer Home's activity (slice 32d), written once and used twice: in the glass pop-up (desktop) and in the
    phone sections. $kind 'p' is an open request (`r`), 'u' a used voucher (`v`). No data: Alpine fills them from GET /api/my/home.
--}}
@if ($kind === 'p')
    <a class="ar" :class="r.stage === 'returned' && 'bad'" :href="'/my-requests/' + r.id">
        <span class="arw"><b x-text="r.pcs + (r.pcs === 1 ? ' pc, ' : ' pcs, ') + r.issue.toLowerCase()"></b><small x-text="r.ticket + ', filed ' + age(r.filed_at).toLowerCase()"></small></span>
        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.5 6l6 6-6 6"/></svg>
        <span class="ars">
            <span class="dots" aria-hidden="true"><template x-for="n in [0, 1, 2, 3]" :key="n"><i :class="n < r.at ? 'on' : n === r.at ? 'now' : ''"></i></template></span>
            <span x-text="r.line"></span>
        </span>
        <span class="arf" x-show="r.remarks" x-text="r.remarks"></span>
    </a>
@else
    <a class="ar" href="/my-vouchers">
        <span class="arw"><b x-text="v.order ? 'Order ' + v.order : 'Used'"></b><small x-text="v.used_at ? day(v.used_at) : ''"></small></span>
        <b class="amt" x-text="peso(v.amount)"></b>
    </a>
@endif

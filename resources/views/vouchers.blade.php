@extends('layouts.app')

@section('title', 'Vouchers · Vouchify')
@section('page', 'vouchers')

@push('assets')
    {{-- before shell.js: the "voucherList" component must exist when Alpine starts. The list look is shared with Requests. --}}
    @vite(['resources/js/vouchers.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/vouchers.css'])
@endpush

@section('content')
    {{-- No data here: vouchers.js reads GET /api/vouchers. Markup follows the prototype's vouchDesk() (slice 26a the list, 26b the pickers and By customer). --}}
    <div class="band">
        <div class="mod" x-data="voucherList">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-2a2 2 0 0 0 0-4zM14 6v12"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>Vouchers</span></p>
                    <h1>Vouchers</h1>
                    <p>What was issued, used and is still usable.</p>
                </div>
            </div>

            <div class="card vst" role="group" aria-label="Status" aria-live="polite" :class="{ four: cards.length === 4 }" :style="'--n:' + cards.length">
                <template x-for="c in cards" :key="c[0]">
                    <button type="button" :class="{ fl: c[0] === 'flag' }" :aria-pressed="status === c[0]" @click="pick(c[0])">
                        <span><svg class="ic" x-show="c[0] === 'flag'" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 21V4M5 4h11l-2 4 2 4H5"/></svg><span x-text="c[1]"></span></span>
                        <b x-text="counts ? peso(counts[c[2]].amt) : ''">&nbsp;</b>
                        <small x-text="counts ? plural(counts[c[2]].n) : ''">&nbsp;</small>
                    </button>
                </template>
            </div>

            <p class="fnote" x-show="counts?.flag.n" x-cloak role="status">
                <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 8v5M12 17h.01M10.300 4l-8 14a2 2 0 0 0 1.700 3h16a2 2 0 0 0 1.700-3l-8-14a2 2 0 0 0-3.400 0z"/></svg>
                <span><b x-text="counts?.flag.n + (counts?.flag.n === 1 ? ' ready voucher has' : ' ready vouchers have')"></b> an amount that looks wrong: <span x-text="peso(flagFrom)"></span> or more.</span>
                <a href="/settings" x-show="can.limit" x-cloak>Change the limit</a>
            </p>

            <div class="card">
                <div class="cap">
                    <div class="find">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                        <input type="search" x-model="q" @input="search()" aria-label="Search code, name or order" placeholder="Search code, name or order" autocomplete="off">
                    </div>
                    <button type="button" class="pk" :class="{ on: customers.length }" aria-haspopup="dialog" @click="openPick('c')">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 20c0-3.500 3.500-6 8-6s8 2.500 8 6"/></svg>
                        <span x-text="customers.length > 1 ? customers.length + ' customers' : customers.length ? customers[0].name : 'Customer'">Customer</span>
                        <svg class="ic dn" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
                    </button>
                    <button type="button" class="pk" :class="{ on: days }" aria-haspopup="dialog" @click="openPick('d')">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 5h14v15H5zM5 10h14M9 3v4M15 3v4"/></svg>
                        <span x-text="days ? dayLabel(days) : 'Issued'">Issued</span>
                        <svg class="ic dn" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
                    </button>
                    <div class="sg" role="group" aria-label="View">
                        <button type="button" :aria-pressed="view === 'list'" @click="setView('list')"><span>List</span></button>
                        <button type="button" :aria-pressed="view === 'who'" @click="setView('who')"><span>By customer</span></button>
                    </div>
                </div>
                <div class="chips" x-show="chipList.length" x-cloak>
                    <template x-for="c in chipList" :key="c.key">
                        <button type="button" class="chp" :aria-label="'Remove filter: ' + c.text" @click="c.drop()"><span x-text="c.text"></span><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                    </template>
                    <button type="button" class="vclr" @click="clearFilters()">Clear all</button>
                </div>
                <table class="mt vl" x-show="view === 'list'">
                    <thead>
                        <tr>
                            <template x-for="c in cols" :key="c[0]">
                                <th :class="c[2]" :aria-sort="c[3] ? (sort === c[0] ? (dir === 'asc' ? 'ascending' : 'descending') : 'none') : null">
                                    <template x-if="c[3]"><button type="button" @click="sortBy(c[0])"><span x-text="c[1]"></span><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 15l6-6 6 6"/></svg></button></template>
                                    <template x-if="!c[3]"><span x-text="c[1]"></span></template>
                                </th>
                            </template>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="i in (vouchers ? 0 : 8)" :key="i"><tr class="sk" aria-hidden="true"><td><i></i></td><td><i class="s"></i></td><td><i class="s"></i></td><td><i class="s"></i></td></tr></template>
                        <template x-for="v in vouchers ?? []" :key="v.id">
                            <tr class="go" :class="{ fg: v.flag }" @click="open(v)">
                                <td>
                                    <span class="vc"><button type="button" class="ids" x-text="v.code"></button><small x-text="v.customer"></small>
                                        <span class="fchip" x-show="v.flag" x-cloak><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 21V4M5 4h11l-2 4 2 4H5"/></svg><span x-text="peso(flagFrom) + ' or more'"></span></span>
                                        <span class="fchip ok" x-show="v.looked" x-cloak><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.500l4.500 4.500L19 7.500"/></svg><span x-text="v.looked ? 'Checked by ' + (v.looked.by ?? 'staff') + ', ' + short(v.looked.at) : ''"></span></span>
                                    </span>
                                </td>
                                <td class="cu"><span class="nm"><span x-text="v.customer"></span><small x-text="v.email"></small></span></td>
                                <td class="or">
                                    <template x-if="v.used"><span><span class="ids" x-show="v.order" x-text="v.order"></span><small x-show="v.used_at" x-text="day(v.used_at)"></small></span></template>
                                    <span class="d" x-show="!v.used">Not used yet</span>
                                </td>
                                <td class="d is" x-text="v.issued ? day(v.issued) : '–'"></td>
                                <td class="stc"><span class="st" :class="v.used ? 's-used' : 's-issued'" x-text="v.used ? 'Used' : 'Ready'"></span></td>
                                <td class="num"><b x-text="peso(v.amount)"></b>
                                    <button type="button" class="fbtn" x-show="v.flag && can.check" x-cloak :disabled="marking" @click.stop="markChecked(v)">Mark as checked</button>
                                </td>
                            </tr>
                        </template>
                        <template x-if="vouchers && !vouchers.length">
                            <tr class="none"><td colspan="6">
                                <span x-show="filtered">No vouchers match these filters. <button type="button" class="vclr" @click="clearFilters(true)">Clear all filters</button></span>
                                <span x-show="!filtered">No vouchers yet. Approved requests show up here.</span>
                            </td></tr>
                        </template>
                    </tbody>
                </table>
                {{-- By customer: one group per customer; opening one reads that customer's vouchers (GET /api/vouchers?customers=ID&per=50). --}}
                <div class="vgs" x-show="view === 'who'" x-cloak>
                    <template x-for="i in (groups ? 0 : 4)" :key="i"><div class="vg sk" aria-hidden="true"><i></i></div></template>
                    <template x-for="g in groups ?? []" :key="g.id">
                        <div class="vg" :class="{ open: g.id in openG }">
                            <button type="button" class="vgh" :aria-expanded="g.id in openG" @click="toggleGroup(g)">
                                <i class="ava" x-text="ini(g.name)"></i>
                                <span class="vn"><b x-text="g.name"></b><small x-text="plural(g.n)"></small></span>
                                <span class="vb"><span class="bar"><i :style="'width:' + share(g) + '%'"></i></span><small x-text="peso(g.used) + ' used'"></small></span>
                                <span class="va"><b x-text="peso(g.usable)"></b><small>still usable</small></span>
                                <svg class="ic dn" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
                            </button>
                            <div class="vgb" x-show="g.id in openG" x-cloak>
                                <p class="mute" x-show="openG[g.id] === null">Loading…</p>
                                <div class="vgt" x-show="openG[g.id]?.items.length">
                                    {{-- the counts leave the status card out, so they only fit when no card is picked --}}
                                    <span x-text="!status && openG[g.id]?.counts ? num(openG[g.id].counts.ready.n) + ' ready, ' + num(openG[g.id].counts.used.n) + ' used' : ''"></span>
                                    <div class="vtg" role="group" aria-label="Show vouchers as">
                                        <button type="button" aria-label="Rows" title="Rows" :aria-pressed="show === 'rows'" @click="setShow('rows')"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg></button>
                                        <button type="button" aria-label="Cards" title="Cards" :aria-pressed="show === 'cards'" @click="setShow('cards')"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z"/></svg></button>
                                    </div>
                                </div>
                                <template x-if="show === 'rows' && openG[g.id]?.items.length">
                                    <div>
                                        <div class="vrw hd" aria-hidden="true"><span>Code</span><span>Issued</span><span>Used on</span><span>Status</span><span>Amount</span></div>
                                        <template x-for="v in openG[g.id]?.items ?? []" :key="v.id">
                                            <button type="button" class="vrw" :class="{ used: v.used }" @click="open(v)">
                                                <span class="co"><span x-text="v.code"></span><span class="fchip" x-show="v.flag">Check amount</span></span>
                                                <span class="d w" x-text="v.issued ? day(v.issued) : '–'"></span>
                                                <span class="d w" x-text="usedOn(v) || '–'"></span>
                                                <span class="d m" x-text="v.used ? usedOn(v) : v.issued ? 'Issued ' + day(v.issued) : ''"></span>
                                                <span class="vdt" x-text="v.used ? 'Used' : 'Ready'"></span>
                                                <b x-text="peso(v.amount)"></b>
                                            </button>
                                        </template>
                                    </div>
                                </template>
                                <template x-if="show === 'cards' && openG[g.id]?.items.length">
                                    <div class="vks">
                                        <template x-for="v in openG[g.id]?.items ?? []" :key="v.id">
                                            <button type="button" class="vk" :class="{ used: v.used, oddv: v.flag }" @click="open(v)">
                                                <span class="h"><span x-text="v.code"></span><span class="fchip" x-show="v.flag">Check amount</span><span class="vdt" x-show="!v.flag" x-text="v.used ? 'Used' : 'Ready'"></span></span>
                                                <b x-text="peso(v.amount)"></b>
                                                <span class="d" x-text="v.used ? (v.used_at ? 'Used ' + day(v.used_at) : '') : v.issued ? 'Issued ' + day(v.issued) : ''"></span>
                                            </button>
                                        </template>
                                    </div>
                                </template>
                                <p class="mute" x-show="openG[g.id] && openG[g.id].total > openG[g.id].items.length" x-text="'Showing the latest ' + openG[g.id]?.items.length + ' of ' + num(openG[g.id]?.total) + '. Pick this customer in the List view to see them all.'"></p>
                            </div>
                        </div>
                    </template>
                    <p class="none pad" x-show="groups && !groups.length">
                        <span x-show="filtered">No vouchers match these filters. <button type="button" class="vclr" @click="clearFilters(true)">Clear all filters</button></span>
                        <span x-show="!filtered">No vouchers yet. Approved requests show up here.</span>
                    </p>
                </div>
                <p class="err pad" role="alert" x-show="err" x-text="err"></p>
                <p class="ft" role="status">
                    <span x-text="foot"></span>
                    <span class="pgr" x-show="pageCount > 1">
                        <button type="button" :disabled="page <= 1 || busy" @click="go(page - 1)" aria-label="Previous page"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M14.500 6l-6 6 6 6"/></svg></button>
                        <span x-text="'Page ' + page + ' of ' + pageCount"></span>
                        <button type="button" :disabled="page >= pageCount || busy" @click="go(page + 1)" aria-label="Next page"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg></button>
                    </span>
                </p>
            </div>

            {{-- The Customer picker: who has vouchers, with what each can still use. A pick applies at once. --}}
            <dialog class="drawer" x-ref="pickC" aria-labelledby="pkc-h" @click="$event.target === $el && $el.close()">
                <form novalidate @submit.prevent>
                    <div class="dh">
                        <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 20c0-3.500 3.500-6 8-6s8 2.500 8 6"/></svg></span>
                        <h2 id="pkc-h">Customer</h2>
                        <button type="button" @click="$refs.pickC.close()" aria-label="Close"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                    </div>
                    <div class="fields">
                        <div class="find">
                            <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                            <input type="search" x-model="pq" @input="searchPick()" aria-label="Search customers" placeholder="Search name or email" autocomplete="off">
                        </div>
                        <div class="pkl">
                            <template x-for="c in pickRows" :key="c.id">
                                <label>
                                    <input type="checkbox" :checked="picked(c.id)" @change="toggle(c)">
                                    <i class="ava" x-text="ini(c.name)"></i>
                                    <span><b x-text="c.name"></b><small x-text="c.usable === null ? 'Picked' : peso(c.usable) + ' usable'"></small></span>
                                </label>
                            </template>
                            <p class="mute" x-show="pickList === null">Loading…</p>
                            <p class="mute" x-show="pickList && !pickRows.length">No customer by that name.</p>
                            <p class="mute" x-show="pickList && pickList.length >= 30">Showing the first 30. Type to find others.</p>
                        </div>
                    </div>
                    <div class="foot">
                        <button class="btn alt" type="button" x-show="customers.length" x-cloak @click="clearCustomers()">Clear</button>
                        <button class="btn" type="button" @click="$refs.pickC.close()">Done</button>
                    </div>
                </form>
            </dialog>

            {{-- The Issued picker: any time, or the last 7, 30 or 90 days. --}}
            <dialog class="drawer" x-ref="pickD" aria-labelledby="pkd-h" @click="$event.target === $el && $el.close()">
                <form novalidate @submit.prevent>
                    <div class="dh">
                        <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 5h14v15H5zM5 10h14M9 3v4M15 3v4"/></svg></span>
                        <h2 id="pkd-h">Issued</h2>
                        <button type="button" @click="$refs.pickD.close()" aria-label="Close"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                    </div>
                    <div class="fields">
                        <fieldset class="pkl">
                            <legend>Issued</legend>
                            <template x-for="d in dayChoices" :key="d[0]">
                                <label><input type="radio" name="vd" :value="d[0]" :checked="days === d[0]" @change="setDays(d[0])"><span><b x-text="d[1]"></b></span></label>
                            </template>
                        </fieldset>
                    </div>
                </form>
            </dialog>

            {{-- One voucher: the coral ticket with the code, and what happened to it (prototype: the voucher drawer). --}}
            <dialog class="drawer" x-ref="drawer" aria-labelledby="vch-h" @click="$event.target === $el && $el.close()" @close="cur = null">
                <form novalidate @submit.prevent>
                    <div class="dh">
                        <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-2a2 2 0 0 0 0-4zM14 6v12"/></svg></span>
                        <h2 id="vch-h" x-text="cur?.code"></h2>
                        <button type="button" @click="$refs.drawer.close()" aria-label="Close"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                    </div>
                    <div class="fields" x-show="cur">
                        <div class="tk" :class="{ used: cur?.used }">
                            <span><small x-text="cur?.customer"></small><b x-text="cur ? peso(cur.amount) : ''"></b><em x-text="cur?.code"></em></span>
                            <span x-html="cur?.used ? 'Used' + (cur.used_at ? '<br>' + short(cur.used_at) : '') : 'Ready<br>to use'"></span>
                        </div>
                        <p class="fnote" x-show="cur?.flag" x-cloak><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 21V4M5 4h11l-2 4 2 4H5"/></svg><span>Needs a look: the amount is <span x-text="peso(flagFrom)"></span> or more.</span></p>
                        <p class="fnote ok" x-show="cur?.looked" x-cloak><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.500l4.500 4.500L19 7.500"/></svg><span x-text="cur?.looked ? 'Checked by ' + (cur.looked.by ?? 'staff') + ', ' + day(cur.looked.at) : ''"></span></p>
                        <dl class="kv">
                            <dt>Customer</dt><dd><span x-text="cur?.customer"></span><small class="sm" x-text="cur?.email"></small></dd>
                            <dt>Issued</dt><dd x-text="cur?.issued ? day(cur.issued) : '–'"></dd>
                            <dt>Approved by</dt><dd x-text="cur?.approver ?? 'Not recorded'"></dd>
                            <dt>Request</dt><dd><a :href="'/requests/' + cur?.request" x-text="cur?.ticket"></a></dd>
                            <dt>Used on</dt>
                            <dd>
                                <span x-show="!cur?.used">Not used yet</span>
                                <span x-show="cur?.used"><span x-show="cur?.order" x-text="cur?.order"></span><span x-show="!cur?.order">Used</span><small class="sm" x-show="cur?.used_at" x-text="cur?.used_at ? day(cur.used_at) : ''"></small></span>
                            </dd>
                        </dl>
                        <p class="err" role="alert" x-show="drawerErr" x-text="drawerErr"></p>
                    </div>
                    <div class="foot">
                        <button class="btn" type="button" @click="copy()"><span x-text="copied ? 'Copied' : 'Copy code'">Copy code</span></button>
                        <button class="btn alt" type="button" x-show="cur?.flag && can.check" x-cloak :disabled="marking" @click="markChecked(cur)"><span x-text="marking ? 'Saving…' : 'Mark as checked'">Mark as checked</span></button>
                        <button class="btn alt" type="button" x-show="cur?.resend" x-cloak :disabled="sending" @click="resend()"><span x-text="sending ? 'Queueing…' : 'Resend email'">Resend email</span></button>
                    </div>
                </form>
            </dialog>

            <div class="toast" role="status" x-show="msg" x-cloak x-transition.opacity x-text="msg"></div>
        </div>
    </div>
@endsection

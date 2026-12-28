{{-- The request screen's body, shared by the full page (request.blade.php) and the popup (requests.blade.php).
     It lives inside an element with x-data="request". $page: the full page, which adds its own Back row above. --}}
        <div class="band">
            @if ($page ?? false)
            <div class="crumb">
                <a class="bk" href="{{ route(($mine ?? false) ? 'my.requests' : 'requests.index') }}"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M14.500 6l-6 6 6 6"/></svg>Back to Requests</a>
                @include('partials.request-stepper')
            </div>
            @endif

            <template x-if="gone">
                <div class="rq-gone">
                    <h1>Request not found</h1>
                    <p class="mute">It may have been removed, or it is not one of yours.</p>
                </div>
            </template>
            <p class="err" role="alert" x-show="err" x-text="err"></p>

            <template x-if="!r && !gone && !err">
                <div class="rq-sk" aria-hidden="true"><i class="h"></i><i class="s"></i><i class="e"></i></div>
            </template>

            <template x-if="r">
                <div>
                    <h1 class="brk" x-text="headline"></h1>
                    <p class="row"><span class="st" :class="chip(r.stage)" x-text="r.status"></span><span x-text="r.ticket + ', filed ' + when(r.filed_at)"></span></p>
                    <div class="prg" :class="{ go: at > start }" x-show="at > 0" :style="{ '--from': start, '--to': at, '--ms': (at - start) * 0.55 + 's' }">
                        <div class="trk"><i></i><b x-show="working"></b></div>
                        <ol class="steps">
                            <template x-for="s in steps" :key="s.label">
                                <li :class="{ on: s.on, bad: s.bad, now: s.now }" :style="{ '--w': s.w }" :aria-current="s.cur ? 'step' : null">
                                    <span class="nd"><svg aria-hidden="true" viewBox="0 0 60 72"><use :href="'#e-' + s.icon"/></svg></span>
                                    <span x-text="s.label"></span>
                                </li>
                            </template>
                        </ol>
                    </div>
                </div>
            </template>
        </div>

        <div class="band white" x-show="r" x-cloak>
            <div class="rq-wrap">
                <div class="det">
                    <div class="stack">
                        <div class="say2" x-show="banner">
                            <b x-text="banner?.title"></b>
                            <p x-text="r?.remarks"></p>
                        </div>

                        <div class="say2" x-show="noVoucher" x-cloak>
                            <b>No voucher yet</b>
                            <p x-text="noVoucher"></p>
                        </div>

                        <div class="say2 ok" x-show="raNote" x-cloak>
                            <b x-text="raNote?.title"></b>
                            <p x-text="raNote?.text"></p>
                        </div>

                        <div class="say2" x-show="r?.same_dr" x-cloak>
                            <b>Another request has this DR</b>
                            <p>See <a href="#" @click.prevent="go(r.same_dr.id)" x-text="r?.same_dr?.ticket"></a> and check it is not the same claim twice. One delivery gets one voucher.</p>
                        </div>
                        <div class="say2" x-show="r?.covered_by" x-cloak>
                            <b>Covered</b>
                            <p>One delivery gets one voucher. This request is covered by <a href="#" @click.prevent="go(r.covered_by.id)" x-text="r?.covered_by?.ticket"></a>.</p>
                        </div>
                        <div class="say2" x-show="r?.other && !r.covered_by" x-cloak>
                            <b x-text="r?.other?.source === 'ra' ? 'The RA app also filed this DR' : 'The customer also filed this DR'"></b>
                            <p><a href="#" @click.prevent="go(r.other.id)" x-text="r?.other?.ticket"></a>, <span x-text="r?.other ? r.other.pcs + (r.other.pcs === 1 ? ' pc' : ' pcs') + ', ' + r.other.status : ''"></span>. One delivery gets one voucher. <span x-show="r?.other?.other_customer">The two are under different customer emails: check which one is right.</span></p>
                        </div>

                        <div class="evi">
                            <div>
                                <h2>Proof</h2>
                                <div class="proofs" x-show="photos?.length" x-cloak>
                                    <template x-for="p in photos ?? []" :key="p.id">
                                        <a class="pf" :href="p.url" target="_blank" rel="noopener" @click="open($event, p)" :aria-label="'Open ' + p.name">
                                            <template x-if="!p.pdf && (!p.drive || p.ready)"><img :src="p.url" alt="" loading="lazy"></template>
                                            <template x-if="p.pdf"><div class="ph">PDF</div></template>
                                            <template x-if="p.drive && !p.ready"><div class="ph sm" x-text="p.failed ? 'Photo unavailable' : 'Loading photo…'"></div></template>
                                            <span x-text="p.name"></span>
                                        </a>
                                    </template>
                                </div>
                                <p class="mute" x-show="photos && !photos.length" x-cloak x-text="mine ? 'No photos yet.' : r?.source === 'ra' ? 'No photos. This came from the RA, not from the customer.' : r?.source === 'import' ? 'No photos. This was imported from the old sheet.' : 'No photos yet.'"></p>
                            </div>
                            <div class="stack">
                                <template x-if="bos">
                                    <section class="bos" :class="bos.cls" data-tour="bos">
                                        <h2 x-text="bos.title"></h2>
                                        <p x-text="bos.text"></p>
                                        <table class="cmp" x-show="bos.rows">
                                            <thead><tr><th></th><th>Request</th><th>BOS</th><th></th></tr></thead>
                                            <tbody>
                                                <template x-for="row in bos.rows ?? []" :key="row.label">
                                                    <tr :class="{ no: row.ok === false }">
                                                        <th scope="row" x-text="row.label"></th>
                                                        <td x-text="row.a"></td>
                                                        <td x-text="row.b"></td>
                                                        <td>
                                                            <svg x-show="row.ok === true" viewBox="0 0 24 24" role="img" aria-label="Match"><path d="M5 13l4.500 4.500L19 7"/></svg>
                                                            <svg x-show="row.ok === false" viewBox="0 0 24 24" role="img" aria-label="Different"><path d="M6 6l12 12M18 6 6 18"/></svg>
                                                        </td>
                                                    </tr>
                                                </template>
                                            </tbody>
                                        </table>
                                        <p class="mute" x-show="bos.unmapped">The customer code is not mapped to a customer yet, so it cannot be compared.</p>
                                        <template x-if="bos.lines.length">
                                            <div>
                                                <table class="cmp lines">
                                                    <thead><tr><th>Returned in BOS</th><th class="n">Pcs</th><th class="n">Amount</th></tr></thead>
                                                    <tbody>
                                                        <template x-for="l in bos.lines" :key="l.code">
                                                            <tr><td x-text="l.item"></td><td class="n" x-text="l.pcs"></td><td class="n" x-text="peso(l.amount)"></td></tr>
                                                        </template>
                                                        <tr class="tot"><th scope="row">Amount from BOS</th><td class="n"></td><td class="n" x-text="peso(r.check.amount)"></td></tr>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </template>
                                    </section>
                                </template>

                                <dl>
                                    <dt>Shopify email</dt><dd x-text="r?.email"></dd>
                                    <dt>DR number</dt><dd x-text="r?.dr" data-tour="dr"></dd>
                                    <dt>Order</dt><dd x-text="r?.order"></dd>
                                    <dt>Delivered</dt><dd x-text="r ? day(r.delivered) : ''"></dd>
                                    <dt>Issue</dt><dd x-text="r?.issue"></dd>
                                    <dt>Quantity</dt><dd x-text="r ? r.pcs + (r.pcs === 1 ? ' pc' : ' pcs') : ''"></dd>
                                    <dt>Account specialist</dt><dd x-text="r?.specialist ?? 'Not assigned'"></dd>
                                    <template x-if="r?.notes"><dt>Notes</dt></template>
                                    <template x-if="r?.notes"><dd x-text="r.notes"></dd></template>
                                </dl>
                            </div>
                        </div>

                        <div class="hist">
                            <h2>History</h2>
                            <ul class="log" aria-live="polite">
                                <template x-if="!events"><li class="sk" aria-hidden="true"><span></span><i></i></li></template>
                                <template x-for="(e, i) in events ?? []" :key="i">
                                    <li :class="e.k">
                                        <span><b x-text="e.who"></b> <span x-text="e.what"></span></span>
                                        <time x-text="when(e.at)"></time>
                                        <p x-show="e.note" x-text="e.note"></p>
                                    </li>
                                </template>
                            </ul>
                        </div>
                    </div>

                    <aside class="stick sheet" id="act">
                        <h2 x-text="panel.title"></h2>
                        <p x-text="panel.text"></p>

                        {{-- Account specialist: endorse it, or return it with remarks. Logistics: approve with an amount, or send it back with remarks. --}}
                        {{-- a customer: the proof their account specialist asked for --}}
                        <input type="file" x-ref="photo" accept="image/*,application/pdf" multiple hidden @change="addPhotos($event.target)">
                        <template x-if="can('photo')">
                            <button type="button" class="btn" :disabled="busy" @click="$refs.photo.click()"
                                x-text="busy ? 'Sending…' : photos?.length ? 'Add another photo' : 'Add a photo'"></button>
                        </template>
                        <template x-if="can('confirm')">
                            <a class="btn" :href="'/my-requests/' + r.id + '/confirm'">Check and confirm</a>
                        </template>
                        <template x-if="can('fix')">
                            <a class="btn" :href="(mine ? '/my-requests/' : '/requests/') + r.id + '/fix'">Fix and resend</a>
                        </template>
                        <template x-if="can('reopen')">
                            <button class="btn" type="button" :disabled="busy" @click="act('reopen')">Reopen request</button>
                        </template>
                        <template x-if="can('edit') && edit">
                            <form class="stack" @submit.prevent="act('edit')">
                                <h3>Edit details</h3>
                                <label for="ed-type">Type of concern
                                    <select id="ed-type" x-model="edit.issue_type_id">
                                        <template x-for="o in r.issue_options" :key="o.id"><option :value="o.id" :selected="o.id == edit.issue_type_id" x-text="o.name"></option></template>
                                    </select>
                                </label>
                                <label for="ed-order">Order reference<input id="ed-order" type="text" autocomplete="off" x-model="edit.order_reference"></label>
                                <label for="ed-date">Delivery date<input id="ed-date" type="date" x-model="edit.dr_date"></label>
                                <label for="ed-pcs">Pieces<input id="ed-pcs" type="number" inputmode="numeric" min="1" x-model="edit.pcs_claimed"></label>
                                <button class="btn" :disabled="busy">Save changes</button>
                                <button class="btn alt" type="button" @click="edit = null">Cancel</button>
                            </form>
                        </template>
                        <template x-if="can('endorse') && !edit">
                            <button class="btn" type="button" data-tour="endorse" :disabled="busy" @click="act('endorse')">Endorse to Logistics</button>
                        </template>
                        <template x-if="can('approve')">
                            <div class="stack" data-tour="approve">
                                <label for="rv-amt" data-tour="amount">Voucher amount (₱)<input id="rv-amt" type="text" inputmode="decimal" autocomplete="off" x-model="amount" @keydown.enter.prevent="amountOk && act('approve')"></label>
                                <button class="btn" type="button" data-tour="approve-btn" :disabled="busy || !amountOk" @click="act('approve')" x-text="amountOk ? 'Approve ' + peso(amount) + ' voucher' : 'Enter the amount to approve'"></button>
                            </div>
                        </template>
                        <template x-if="can('edit') && !edit">
                            <button class="btn alt" type="button" @click="startEdit()">Edit details</button>
                        </template>
                        <template x-if="can('ask_photo')">
                            <button class="btn alt" type="button" :disabled="busy || asked" @click="askPhoto()" x-text="asked ? 'Asked. We email them within a minute.' : 'Ask for a photo'"></button>
                        </template>
                        <template x-if="can('return') && !edit">
                            <div class="stack" data-tour="return">
                                <h3>Something wrong?</h3>
                                <label for="rv-because">Reason
                                    <select id="rv-because" x-model="why">
                                        <option value="">Pick one</option>
                                        <option value="duplicate">Duplicate SI Number</option>
                                        <option value="attachment">Incorrect Attachments</option>
                                    </select>
                                </label>
                                <label for="rv-note">Note for the customer (optional)<textarea id="rv-note" rows="3" maxlength="1000" x-model="remarks"></textarea></label>
                                <button class="btn alt" type="button" :disabled="busy || !why" @click="act('return')">Return to customer</button>
                            </div>
                        </template>
                        <template x-if="can('send_back')">
                            <div class="stack" data-tour="return">
                                <h3>Doesn’t match?</h3>
                                <label for="rv-why" x-show="reasons.length">Reason
                                    <select id="rv-why" x-model="reason" @change="remarks = reason">
                                        <option value="">Pick one or write your own</option>
                                        <template x-for="w in reasons" :key="w"><option :value="w" x-text="w"></option></template>
                                    </select>
                                </label>
                                <label for="rv-rem">Remarks for the account specialist<textarea id="rv-rem" rows="3" maxlength="1000" x-model="remarks"></textarea></label>
                                <button class="btn alt" type="button" :disabled="busy || !remarks.trim()" @click="act('send_back')">Return to account specialist</button>
                            </div>
                        </template>
                        <template x-if="can('reject')">
                            <div class="stack">
                                <h3 x-text="r?.stage === 'endorsed' ? 'Not to be paid?' : 'Close this request'"></h3>
                                <label for="rv-close"><span x-text="r?.stage === 'endorsed' ? 'Why is it disapproved?' : 'Why is it being closed?'"></span><textarea id="rv-close" rows="3" maxlength="1000" x-model="closeWhy"></textarea></label>
                                <button class="btn alt" type="button" :disabled="busy || !closeWhy.trim()" @click="act('reject')" x-text="r?.stage === 'endorsed' ? 'Disapprove' : 'Reject request'"></button>
                            </div>
                        </template>
                        <template x-if="can('cover')">
                            <div class="stack">
                                <h3>Same delivery, two requests</h3>
                                <p x-text="'Keep this one and close ' + r.other.ticket + ' as covered by it.'"></p>
                                <button class="btn alt" type="button" :disabled="busy" @click="coverOther()">Keep this, cover the other</button>
                            </div>
                        </template>
                        <template x-if="can('resend')">
                            <div class="stack">
                                <h3>Customer didn’t get it?</h3>
                                <p x-text="sent ? 'Queued. The email goes out within a minute.' : 'Send the voucher email again to ' + r.email + '.'"></p>
                                <button class="btn alt" type="button" :disabled="busy || sent" @click="resend()">Resend email</button>
                            </div>
                        </template>
                        <p class="err" role="alert" x-ref="msg" x-show="msg" x-text="msg"></p>
                    </aside>
                </div>
            </div>
        </div>

        {{-- The photo viewer, a full-screen lightbox: the whole picture fitted to the screen; zoom (buttons, wheel, double-click, pinch, drag
             when zoomed), rotate by 90°, download; the arrows (and the arrow keys) step through the request's photos. Keys: + - 0 R.
             Esc, the X or a click on the dark around it closes it. --}}
        <dialog class="lb" x-ref="lb" @click="outside($event) && $el.close()" @close="view = null" @keydown.window="keys($event)" @resize.window="fitPic()" aria-label="Proof photo">
            <div class="lbh">
                <b x-text="view ? view.name + (pics.length > 1 ? ' · ' + (pics.indexOf(view) + 1) + ' of ' + pics.length : '') : ''"></b>
                <div class="lbt" role="toolbar" aria-label="Photo tools">
                    <button class="lbb" type="button" @click="zoom(-1)" :disabled="z <= 1" aria-label="Zoom out"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"/></svg></button>
                    <button class="lbz" type="button" @click="resetPic()" x-text="Math.round(z * 100) + '%'" aria-label="Reset zoom and rotation"></button>
                    <button class="lbb" type="button" @click="zoom(1)" :disabled="z >= 4" aria-label="Zoom in"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></button>
                    <button class="lbb" type="button" @click="rotate()" aria-label="Rotate"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11a8 8 0 1 0-2.3 5.7M20 4v7h-7"/></svg></button>
                    <a class="lbb" :href="view?.url" :download="dlName()" aria-label="Download photo"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg></a>
                </div>
                <button class="lbb" type="button" @click="$refs.lb.close()" aria-label="Close photo"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
            </div>
            <div class="lbs" x-ref="stage" :class="{ drag: pts.size }" @wheel.prevent="zoomTo(z * ($event.deltaY < 0 ? 1.2 : 1 / 1.2))" @dblclick="onPic($event) && (z > 1 ? resetPic(false) : zoomTo(2))"
                 @pointerdown="down($event)" @pointermove="move($event)" @pointerup="up($event)" @pointercancel="up($event)">
                <template x-if="view"><img x-ref="pic" :src="view.url" :alt="view.name" draggable="false" @load="fitPic()"
                     :style="`transform: translate(${px}px, ${py}px) rotate(${rot}deg) scale(${z * fit})`" :class="{ zoomed: z > 1 }"></template>
            </div>
            <button class="lbb lbn" type="button" x-show="pics.length > 1" @click="step(-1)" aria-label="Previous photo"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg></button>
            <button class="lbb lbn nx" type="button" x-show="pics.length > 1" @click="step(1)" aria-label="Next photo"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5l7 7-7 7"/></svg></button>
        </dialog>

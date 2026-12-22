@extends('layouts.app')

@section('title', 'Users · Vouchify')
@section('page', 'users')

@push('assets')
    {{-- before shell.js: the "users" component must exist when Alpine starts. The list look is shared with Requests and Items. --}}
    @vite(['resources/js/users.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/items.css', 'resources/css/users.css'])
@endpush

@section('content')
    {{-- No data here: users.js reads GET /api/users. Markup follows the prototype-v2 usersPage(), userRows() and userForm() (slice 21). --}}
    <div class="band">
        <div class="mod" x-data="users">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 11a3.5 3.5 0 1 0-.01 0M2.5 20c0-4 3-6 6.500-6s6.500 2 6.500 6M16 4.500a3.500 3.500 0 0 1 0 6.500M18 14c2.500.700 3.500 3 3.500 6"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>Users</span></p>
                    <h1>Users</h1>
                    <p>Everyone who can sign in, and the role each one has.</p>
                </div>
                <button class="btn" type="button" x-show="can.add" x-cloak @click="open()">
                    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>Add user
                </button>
            </div>

            <div class="card">
                <div class="cap">
                    <div class="find">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                        <input type="search" x-model="q" aria-label="Search name or email" placeholder="Search name or email" autocomplete="off">
                    </div>
                    <div class="sg" role="group" aria-label="Filter users">
                        <template x-for="c in chips" :key="c[0]">
                            <button type="button" :aria-pressed="show === c[0]" @click="pick(c[0])"><span x-text="c[1]"></span><i x-text="items ? count(c[0]) : ''"></i></button>
                        </template>
                    </div>
                </div>
                <table class="mt ul">
                    <thead><tr><th>Name</th><th class="n">Role</th><th class="n">Status</th><th class="n">Last sign-in</th><th class="n"><span class="sr">Open</span></th></tr></thead>
                    <tbody>
                        <template x-for="i in (items ? 0 : 5)" :key="i"><tr class="sk" aria-hidden="true"><td><i></i></td><td class="n"><i class="s"></i></td><td class="n"><i class="s"></i></td><td class="n"></td><td class="n"></td></tr></template>
                        <template x-for="u in shown" :key="u.id">
                            <tr :class="{ off: !u.is_active, flash: flash === u.id }">
                                <td>
                                    <div class="who">
                                        <i class="ava" x-text="initials(u.name)"></i>
                                        <span>
                                            <button type="button" @click="open(u)" x-text="u.name"></button><em class="you" x-show="u.id === meId">You</em>
                                            <small x-text="u.email"></small>
                                        </span>
                                    </div>
                                </td>
                                <td class="n"><span class="rc"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="roleIcon(u.role_id)"/></svg><span x-text="role(u.role_id)?.name"></span></span></td>
                                <td class="n"><span class="st" :class="!u.is_active ? 's-used' : u.invited ? 's-review' : 's-issued'" x-text="!u.is_active ? 'Turned off' : u.invited ? 'Invited' : 'Active'"></span></td>
                                <td class="n d" x-text="u.last_login_at ? seen(u.last_login_at) : 'Never signed in'"></td>
                                <td class="n"><span class="pen"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg></span></td>
                            </tr>
                        </template>
                        <template x-if="items && !shown.length">
                            <tr class="none"><td colspan="5">No one matches. Try another search or filter.</td></tr>
                        </template>
                    </tbody>
                </table>
                <p class="ft" role="status" x-text="items ? 'Showing ' + shown.length + ' of ' + items.length + ' users.' : 'Loading'"></p>
            </div>

            {{-- Add (no id) or edit one person. Own account: role and sign-in locked. users.view without users.edit: read only. --}}
            <dialog class="drawer" x-ref="drawer" aria-labelledby="user-h" @click="$event.target === $el && $el.close()">
                <form novalidate @submit.prevent="save()">
                    <div class="dh">
                        <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 11a3.5 3.5 0 1 0-.01 0M2.5 20c0-4 3-6 6.500-6s6.500 2 6.500 6M16 4.500a3.500 3.500 0 0 1 0 6.500M18 14c2.500.700 3.500 3 3.500 6"/></svg></span>
                        <h2 id="user-h" x-text="form.id ? 'Edit user' : 'Add a user'"></h2>
                        <button type="button" @click="$refs.drawer.close()" aria-label="Close"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                    </div>
                    <div class="fields">
                        <p class="note" x-show="form.id && !can.edit"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12zM12 9a3 3 0 1 0 .01 0"/></svg>Your role can view users but not change them.</p>
                        <template x-if="form.id">
                            <div class="uhd"><i class="ava" x-text="initials(form.name || '?')"></i><span><b x-text="form.email"></b><small x-text="form.seen ? 'Last signed in ' + seen(form.seen) : 'Has not signed in yet'"></small></span></div>
                        </template>
                        <fieldset class="bare" :disabled="locked">
                            <div class="fields">
                                <label for="u-name">Full name<input id="u-name" x-ref="name" x-model="form.name" maxlength="120" autocomplete="off" required></label>
                                <label for="u-email" x-show="!form.id">Email<input id="u-email" type="email" x-model="form.email" maxlength="190" autocomplete="off" required></label>
                                <p class="note" x-show="form.self"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M7.500 11V8a4.500 4.500 0 0 1 9 0v3M5.500 11h13v9.500h-13zM12 15v2"/></svg>You can’t change your own role or turn off your own sign-in, so the system always keeps an admin.</p>
                                <fieldset class="cho rch" :disabled="form.self">
                                    <legend class="lab">Role</legend>
                                    <template x-for="r in cardRoles" :key="r.id">
                                        <label>
                                            <input type="radio" name="u-role" :value="r.id" :checked="form.role_id === r.id" @change="form.role_id = r.id">
                                            <span class="pic" aria-hidden="true"><svg class="ic" viewBox="0 0 24 24"><path :d="roleIcon(r.id)"/></svg></span>
                                            <span><span x-text="r.name"></span><small x-text="r.description"></small></span>
                                        </label>
                                    </template>
                                </fieldset>
                                <fieldset class="cho rch" x-show="!form.id">
                                    <legend class="lab">How will they sign in?</legend>
                                    <label>
                                        <input type="radio" name="u-mode" value="invite" x-model="form.mode">
                                        <span class="pic" aria-hidden="true"><svg class="ic" viewBox="0 0 24 24"><path d="M3.500 6h17v12h-17zM3.500 7l8.500 6.500L20.500 7"/></svg></span>
                                        <span><span>Email them an invite</span><small>They get an email with a link to set their own password. The link works once and expires after the number of days set in Settings.</small></span>
                                    </label>
                                    <label>
                                        <input type="radio" name="u-mode" value="password" x-model="form.mode">
                                        <span class="pic" aria-hidden="true"><svg class="ic" viewBox="0 0 24 24"><path d="M7.500 11V8a4.500 4.500 0 0 1 9 0v3M5.500 11h13v9.500h-13zM12 15v2"/></svg></span>
                                        <span><span>Type a password</span><small>You choose a password and hand it to them yourself.</small></span>
                                    </label>
                                </fieldset>
                                <div class="tgl" x-show="form.id">
                                    <div><label for="u-on">Can sign in</label><small>Turning this off blocks sign-in. Their requests and history stay.</small></div>
                                    <input class="sw" type="checkbox" role="switch" id="u-on" x-model="form.is_active" :disabled="form.self">
                                </div>
                                <label for="u-pw" x-show="form.id || form.mode === 'password'"><span x-text="form.id ? 'New password (leave empty to keep it)' : 'Password'"></span>
                                    <input id="u-pw" type="text" x-model="form.password" maxlength="255" autocomplete="off" placeholder="At least 8 characters">
                                </label>
                            </div>
                        </fieldset>
                        <div class="lnk" x-show="canLink">
                            <p class="note" x-show="linkNote"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M3.500 6h17v12h-17zM3.500 7l8.500 6.500L20.500 7"/></svg><span x-text="linkNote"></span></p>
                            <button type="button" class="btn alt wide" :disabled="busy || cur?.invite_queued || !cur?.is_active" @click="sendLink()">
                                <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M3.500 6h17v12h-17zM3.500 7l8.500 6.500L20.500 7"/></svg><span x-text="linkLabel"></span>
                            </button>
                            <small class="mute" x-show="cur && !cur.is_active">Turn sign-in on, save, then send the link.</small>
                        </div>
                        <p class="err" role="alert" x-text="err"></p>
                    </div>
                    <div class="foot">
                        <button class="btn" type="submit" x-show="!locked" :disabled="busy">Save</button>
                        <button class="btn alt" type="button" @click="$refs.drawer.close()" x-text="locked ? 'Close' : 'Cancel'"></button>
                    </div>
                </form>
            </dialog>

            <div class="toast" role="status" x-show="msg" x-cloak x-transition.opacity x-text="msg"></div>
        </div>
    </div>
@endsection

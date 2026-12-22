@extends('layouts.app')

@section('title', 'Roles · Vouchify')
@section('page', 'team')

@push('assets')
    {{-- before shell.js: the "team" component must exist when Alpine starts --}}
    @vite(['resources/js/team.js', 'resources/css/lists.css', 'resources/css/customers.css'])
@endpush

@section('content')
    {{-- No data here: team.js reads GET /api/team/roles. The people moved to /users (slice 21); slice 22 replaces this page. --}}
    <div class="band">
        <div class="mod" x-data="team">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l7.5 3v5.5c0 4.700-3.200 8.300-7.500 9.700-4.300-1.400-7.500-5-7.500-9.700V6zM9 12l2.200 2.200L15.500 10"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>Roles</span></p>
                    <h1>Roles</h1>
                    <p>What each role can do. People are on the Users page.</p>
                </div>
            </div>

            <div class="card" x-show="matrix">
                <div class="cap"><div><h2>What each role can do</h2><p class="mute">Changes apply right away. Whoever endorses a request can never approve the same one.</p></div>
                    <div class="sg proles" role="group" aria-label="Role">
                    <template x-for="r in matrix?.roles ?? []" :key="r.id"><button type="button" @click="pick = r.id" :aria-pressed="pick === r.id" x-text="r.name.replace('Account ', '')"></button></template>
                </div>
                </div>
                <table class="perm">
                    <thead><tr><th><span class="sr">Permission</span></th><template x-for="r in matrix?.roles ?? []" :key="r.id"><th :class="{ cur: pick === r.id }" x-text="r.name"></th></template></tr></thead>
                    <tbody>
                        <template x-for="(p, i) in matrix?.permissions ?? []" :key="p.code">
                            <tr>
                                <td><span class="pl" x-text="p.name"></span></td>
                                <template x-for="r in matrix.roles" :key="r.id">
                                    <td :class="{ cur: pick === r.id }">
                                        <label><input class="sw" type="checkbox" role="switch" :checked="r.grants.includes(p.code)" :aria-label="r.name + ': ' + p.name" :disabled="r.locked.includes(p.code)" @change="grant(r, p, $event)"></label>
                                    </td>
                                </template>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>

            <div class="toast" role="status" x-show="msg" x-cloak x-transition.opacity x-text="msg"></div>
        </div>
    </div>
@endsection

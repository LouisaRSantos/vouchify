@extends('layouts.app')

@section('title', 'Settings · Vouchify')
@section('page', 'settings')

@push('assets')
    {{-- before shell.js: the "settings" component must exist when Alpine starts --}}
    @vite(['resources/js/settings.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/settings.css'])
@endpush

@section('content')
    {{-- No data here: settings.js reads GET /api/settings. Each value saves on its own with PUT /api/settings/{key}. --}}
    <div class="band">
        <div class="mod" x-data="settings">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h9M17 7h3M4 17h3M11 17h9M15 4.500v5M9 14.500v5"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>Settings</span></p>
                    <h1>Settings</h1>
                    <p>How the system checks and approves claims. Each change saves at once.</p>
                </div>
            </div>

            <template x-for="g in groups" :key="g.title">
                <div class="card set">
                    <div class="cap"><div><h2 x-text="g.title"></h2><p class="mute" x-text="g.about"></p></div></div>
                    <template x-for="f in g.fields" :key="f.key">
                        <div class="row" :class="{ sk: !values }">
                            <div class="lbl">
                                <label :for="'s-' + f.key" x-text="f.label"></label>
                                <p class="mute" x-text="f.help"></p>
                                <p class="err" role="alert" x-text="errs[f.key]"></p>
                            </div>
                            <div class="ctl" x-show="values">
                                <template x-if="f.type === 'switch'">
                                    <input class="sw" type="checkbox" role="switch" :id="'s-' + f.key" :checked="values?.[f.key]" @change="flip(f, $event)">
                                </template>
                                <template x-if="f.type === 'peso' || f.type === 'days'">
                                    <span class="num"><span x-show="f.type === 'peso'">₱</span><input :id="'s-' + f.key" type="text" inputmode="decimal" autocomplete="off" :value="values?.[f.key]" @change="save(f, $event.target.value, $event)" @keydown.enter="$event.target.blur()"><span x-show="f.type === 'days'">days</span></span>
                                </template>
                                <template x-if="f.type === 'times'">
                                    <span class="chips" :id="'s-' + f.key">
                                        <template x-for="t in values?.[f.key] ?? []" :key="t"><span class="chip"><span x-text="t"></span><button type="button" :aria-label="'Remove ' + t" @click="dropTime(f, t)">×</button></span></template>
                                        <input type="time" aria-label="Add a time" x-model="newTime" @change="addTime(f)">
                                    </span>
                                </template>
                            </div>
                        </div>
                    </template>
                </div>
            </template>

            <div class="toast" role="status" x-show="msg" x-cloak x-transition.opacity x-text="msg"></div>
        </div>
    </div>
@endsection

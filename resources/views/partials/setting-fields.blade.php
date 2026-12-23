{{-- The editable rows of one Settings section (slice 20, 21b-2). $sec is the section key; the rows come from `fields` in settings.js. --}}
<template x-for="f in fieldsFor('{{ $sec }}')" :key="f.key">
    <div class="srow" :class="{ sk: !draft }">
        <div>
            <label :for="'s-' + f.key" x-text="f.label"></label>
            <small x-text="f.help"></small>
            <small class="err" role="alert" x-text="errs[f.key]"></small>
        </div>
        <div class="sc2" x-show="draft">
            <template x-if="f.type === 'switch'">
                <input class="sw" type="checkbox" role="switch" :id="'s-' + f.key" :checked="draft?.[f.key]" @change="draft[f.key] = $event.target.checked">
            </template>
            <template x-if="f.type === 'peso'">
                <span class="fx"><i>₱</i><input :id="'s-' + f.key" type="text" inputmode="decimal" autocomplete="off" :value="draft?.[f.key]" @input="draft[f.key] = $event.target.value.trim()"></span>
            </template>
            <template x-if="f.type === 'number'">
                <span class="fx sf"><input :id="'s-' + f.key" type="text" inputmode="numeric" autocomplete="off" :value="draft?.[f.key]" @input="draft[f.key] = $event.target.value.trim()"><i x-text="f.unit"></i></span>
            </template>
            <template x-if="f.type === 'email'">
                <span class="fx em"><input :id="'s-' + f.key" type="email" autocomplete="off" spellcheck="false" placeholder="name@example.com" :value="draft?.[f.key]" @input="draft[f.key] = $event.target.value.trim()"></span>
            </template>
            <template x-if="f.type === 'times'">
                <span class="tchips" :id="'s-' + f.key">
                    <template x-for="t in draft?.[f.key] ?? []" :key="t"><span class="chip"><span x-text="t"></span><button type="button" :aria-label="'Remove ' + t" @click="dropTime(f, t)">×</button></span></template>
                    <input type="time" aria-label="Add a time" x-model="newTime" @change="addTime(f)">
                </span>
            </template>
        </div>
    </div>
</template>

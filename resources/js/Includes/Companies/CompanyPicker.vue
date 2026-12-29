<script setup>
import { ref, watch, onBeforeUnmount } from 'vue';
import DBService from '@/Service/Utils/DBService.js';

// Type a symbol or a company name → a dropdown of the companies we already have. Pick one (its com_id is sent) or just finish typing:
// the server then asks to confirm adding it as a NEW company.
const props = defineProps({
    symbol:   { type: String, default: '' },
    exchange: { type: String, default: 'NSE' },
    comId:    { type: [Number, String, null], default: null },
    label:    { type: String, default: 'Stock' },
    cls:      { type: String, default: 'col-12' },
    disabled: { type: Boolean, default: false },
    placeholder: { type: String, default: 'Type a symbol or company name' },
});

const emit = defineEmits(['update:symbol', 'update:exchange', 'update:comId', 'picked']);

const results = ref([]);
const open    = ref(false);
const busy    = ref(false);
const picked  = ref(null);      // the company chosen from the list (shown under the box)
let timer = null, reqId = 0;

function search(q) {
    clearTimeout(timer);
    if (!q.trim()) { results.value = []; open.value = false; return; }
    timer = setTimeout(() => {
        const mine = ++reqId;
        busy.value = true;
        DBService.postData('/api/companies/search', { q }).then((data) => {
            if (mine !== reqId) return;
            busy.value = false;
            results.value = data.success ? data.companies : [];
            open.value = true;
        });
    }, 200);
}

function onInput(e) {
    const v = e.target.value.toUpperCase();
    emit('update:symbol', v);
    emit('update:comId', null);       // typing again means "not the picked one any more"
    picked.value = null;
    search(e.target.value);
}

function pick(c) {
    picked.value = c;
    emit('update:symbol', c.symbol);
    emit('update:exchange', c.exchange);
    emit('update:comId', c.id);
    emit('picked', c);
    open.value = false;
}

function closeLater() { setTimeout(() => (open.value = false), 150); }

// the form was reopened / reset from outside
watch(() => props.comId, (id) => { if (!id) picked.value = null; });
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <div :class="`form-group ${cls}`">
        <label>{{ label }} <span class="text-danger">*</span></label>
        <div class="company-picker">
            <input class="form-control" type="text" autocomplete="off" spellcheck="false" :value="symbol" :disabled="disabled" :placeholder="placeholder"
                   @input="onInput" @focus="results.length && (open = true)" @blur="closeLater" />
            <span v-if="busy" class="spinner-border spinner-border-sm company-picker-busy"></span>
            <div v-if="open" class="company-picker-list">
                <button v-for="c in results" :key="c.id" type="button" class="company-picker-item" @mousedown.prevent="pick(c)">
                    <span class="mono fw-semibold">{{ c.symbol }}</span>
                    <span class="cell-secondary ms-2">{{ c.exchange }}<template v-if="c.zerodha_symbol && c.zerodha_symbol !== c.symbol"> · {{ c.zerodha_symbol }}</template></span>
                    <div v-if="c.name" class="cell-secondary" style="margin:0">{{ c.name }}</div>
                </button>
                <div v-if="!results.length" class="company-picker-none">
                    No company matches “{{ symbol }}” — it will be added as a new {{ exchange }} company when you save (you will be asked to confirm).
                </div>
            </div>
        </div>
        <div v-if="picked" class="cell-secondary mt-1"><i class="bi bi-check-circle-fill text-success"></i> {{ picked.name || picked.symbol }} · {{ picked.exchange }}</div>
    </div>
</template>

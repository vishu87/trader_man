<script setup>
import { ref, watch } from 'vue';
import DBService from '@/Service/Utils/DBService.js';
import { postWithCompanyConfirm } from '@/Service/Utils/CompanyConfirm.js';

// Put a stock into a trade bucket WITHOUT any buy or sell (a trade with no entries yet — record them later in Trades).
// Used from the Watchlist and the Stock Scanner. `item` = { symbol, exchange, com_id? }.
const props = defineProps({
    show: { type: Boolean, required: true },
    item: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved']);

const loading  = ref(false);
const buckets  = ref([]);
const bucketId = ref('');
const notes    = ref('');
const error    = ref('');
const done     = ref('');

watch(() => props.show, (v) => {
    if (!v || !props.item) return;
    error.value = ''; done.value = ''; notes.value = ''; buckets.value = []; bucketId.value = '';
    loading.value = true;
    DBService.postData('/api/trades/buckets', { com_id: props.item.com_id, symbol: props.item.symbol, exchange: props.item.exchange }).then((res) => {
        loading.value = false;
        if (!res.success) { error.value = res.message; return; }
        buckets.value = res.buckets;
        const free = res.buckets.find(b => !b.has);
        bucketId.value = free ? free.id : '';
    });
});

function save() {
    if (!bucketId.value) { error.value = 'Pick a bucket'; return; }
    error.value = ''; loading.value = true;
    const i = props.item;
    postWithCompanyConfirm('/api/trades/save', { com_id: i.com_id, symbol: i.symbol, exchange: i.exchange, bucket_id: bucketId.value, notes: notes.value }).then((res) => {
        loading.value = false;
        if (res.cancelled) return;
        if (!res.success) { error.value = res.message; return; }
        const b = buckets.value.find(x => x.id === bucketId.value);
        done.value = `${i.symbol} added to ${b ? b.name : 'the bucket'}`;
        emit('saved', res);
        setTimeout(() => emit('close'), 900);
    });
}
</script>

<template>
    <Aside :show="show" title="Add to trade bucket" :subtitle="item ? item.exchange + ':' + item.symbol : ''" size="sm" @close="emit('close')">
        <div v-if="error" class="trade-note warn mb-3" style="margin-top:0">{{ error }}</div>
        <div v-if="done" class="trade-note mb-3" style="margin-top:0">{{ done }}</div>

        <div class="row g-3">
            <div class="form-group col-12">
                <label>Bucket <span class="text-danger">*</span></label>
                <select v-model="bucketId" class="form-select" :disabled="loading">
                    <option v-for="b in buckets" :key="b.id" :value="b.id" :disabled="b.has">{{ b.name }}{{ b.has ? ' — already there' : '' }}</option>
                </select>
            </div>
            <div class="form-group col-12">
                <label>Notes</label>
                <input v-model="notes" class="form-control" placeholder="why you are tracking it (optional)" :disabled="loading" />
            </div>
            <p class="col-12 text-muted mb-0" style="font-size:12px">Adds the stock to the bucket as a trade with no buys or sells. Record them later from the Trades page.</p>
        </div>

        <template #footer>
            <div class="d-flex gap-2">
                <button type="button" class="aside-btn-primary" :disabled="loading || !!done" @click="save">{{ loading ? 'Saving…' : 'Add to bucket' }}</button>
                <button type="button" class="aside-btn-cancel" :disabled="loading" @click="emit('close')">Cancel</button>
            </div>
        </template>
    </Aside>
</template>

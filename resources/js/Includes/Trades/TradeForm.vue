<script setup>
import { ref, watch } from 'vue';
import { useForm } from 'vee-validate';
import { postWithCompanyConfirm } from '@/Service/Utils/CompanyConfirm.js';
import CompanyPicker from '@/Includes/Companies/CompanyPicker.vue';
import { todayString } from '@/Service/Utils/Format.js';

// Add a trade: pick the stock, optionally record the first buy right away. Further buys and sells are added from the trade's row.
const props = defineProps({
    show: { type: Boolean, required: true },
    buckets: { type: Array, default: () => [] },
    bucketId: { default: null },   // the bucket being looked at, preselected
});

const emit = defineEmits(['close', 'saved']);

const { handleSubmit, resetForm } = useForm();

const loading = ref(false);
const error   = ref('');
const model   = ref({});

const exchangeOptions = [
    { value: 'NSE', label: 'NSE' },
    { value: 'BSE', label: 'BSE' },
];

watch(() => props.show, (val) => {
    if (!val) return;
    resetForm();
    error.value = '';
    model.value = { bucket_id: props.bucketId || (props.buckets[0] || {}).id || '', com_id: null, symbol: '', exchange: 'NSE', notes: '', qty: '', price: '', charges: '', action_date: todayString() };
});

const submit = handleSubmit(() => {
    error.value = '';
    const m = model.value;
    if ((m.qty === '') !== (m.price === '')) { error.value = 'For a first buy enter both the quantity and the price, or leave both empty'; return; }

    if (!m.bucket_id) { error.value = 'Pick a bucket'; return; }
    if (!(m.symbol || '').trim()) { error.value = 'Pick or type a stock'; return; }
    loading.value = true;
    postWithCompanyConfirm('/api/trades/save', m).then((data) => {
        loading.value = false;
        if (data.cancelled) return;
        if (data.success) {
            emit('saved', { ...data, bucket_id: m.bucket_id });
            emit('close');
        } else {
            error.value = data.message;
        }
    });
});
</script>

<template>
    <Aside :show="show" title="Add Trade" subtitle="A stock you bought (or plan to track) — add its buys and sells as you make them" size="sm" @close="emit('close')">
        <form id="tradeForm" novalidate @submit.prevent="submit()">
            <div v-if="error" class="trade-note warn mb-3" style="margin-top:0">{{ error }}</div>

            <div class="row g-3">
                <div class="form-group col-12">
                    <label>Bucket <span class="text-danger">*</span></label>
                    <select v-model="model.bucket_id" class="form-select" :disabled="loading">
                        <option v-for="b in buckets" :key="b.id" :value="b.id">{{ b.name }}</option>
                    </select>
                </div>
                <CompanyPicker v-model:symbol="model.symbol" v-model:exchange="model.exchange" v-model:com-id="model.com_id" :disabled="loading" />

                <div class="col-12 trade-sub" style="margin-top:6px">First buy (optional)</div>
                <FormInput label="Quantity" name="qty" type="number" v-model="model.qty" cls="col-6" :disabled="loading" />
                <FormInput label="Price" name="price" type="number" v-model="model.price" cls="col-6" :disabled="loading" />
                <div class="form-group col-6">
                    <label>Date</label>
                    <input v-model="model.action_date" type="date" class="form-control" :max="todayString()" :disabled="loading" />
                </div>
                <FormInput label="Charges (₹)" name="charges" type="number" v-model="model.charges" cls="col-6" placeholder="brokerage + taxes" :disabled="loading" />

                <FormInput label="Notes" name="notes" v-model="model.notes" cls="col-12" placeholder="why you took it (optional)" :disabled="loading" />

                <p class="col-12 text-muted mb-0" style="font-size:12px">A stock can be in a bucket once. Leave the buy empty to add it now and record the buy later.</p>
            </div>
        </form>

        <template #footer>
            <div class="d-flex gap-2">
                <button type="submit" form="tradeForm" class="aside-btn-primary" :disabled="loading">{{ loading ? 'Saving…' : 'Add Trade' }}</button>
                <button type="button" class="aside-btn-cancel" :disabled="loading" @click="emit('close')">Cancel</button>
            </div>
        </template>
    </Aside>
</template>

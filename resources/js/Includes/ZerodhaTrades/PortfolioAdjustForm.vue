<script setup>
import { ref, watch } from 'vue';
import { useForm } from 'vee-validate';
import DBService from '@/Service/Utils/DBService.js';
import { fmtNum, fmtPrice, fmtDate } from '@/Service/Utils/Format.js';

// Apply one Zerodha order to a portfolio bucket: a buy adds to the holding and re-averages the price, a sell takes quantity off
// (sold down to nothing = removed from the bucket). The preview shows the holding before and after; nothing changes until Apply.
const props = defineProps({
    show:    { type: Boolean, required: true },
    order:   { type: Object,  default: null },      // the order line from the list
    buckets: { type: Array,   default: () => [] },
});

const emit = defineEmits(['close', 'applied']);

const { handleSubmit, resetForm } = useForm();

const loading = ref(false);
const model   = ref({ bucket_id: '' });
const preview = ref(null);          // { before, after, created, removed } or { error }
const seq = ref(0);

watch(() => props.show, (val) => {
    if (!val) return;
    resetForm();
    model.value = { bucket_id: '' };
    preview.value = null;
});

// the holding before / after, for the chosen bucket
watch(() => model.value.bucket_id, (id) => {
    preview.value = null;
    if (!id || !props.order) return;
    const mine = ++seq.value;
    DBService.postData('/api/zerodha-trades/portfolio-preview', { key: props.order.key, bucket_id: id }).then((d) => {
        if (mine !== seq.value) return;
        preview.value = d.success ? d : { error: d.message };
    });
});

const submit = handleSubmit(() => {
    if (!preview.value || preview.value.error) return;
    loading.value = true;
    DBService.postData('/api/zerodha-trades/portfolio-apply', { key: props.order.key, bucket_id: model.value.bucket_id }).then((d) => {
        loading.value = false;
        if (d.success) { emit('applied', d.message); emit('close'); }
        else alert(d.message);
    }).catch(() => { loading.value = false; });
});
</script>

<template>
    <Aside :show="show" title="Add to portfolio" :subtitle="order ? order.symbol + ' · ' + order.side.toUpperCase() + ' · ' + fmtDate(order.date) : ''" size="sm" @close="emit('close')">
        <form v-if="order" id="adjustForm" novalidate @submit.prevent="submit()">
            <div class="row g-3">
                <div class="col-12">
                    <div class="pa-order">
                        <span class="status-chip" :class="order.side === 'buy' ? 'chip-green' : 'chip-red'" style="text-transform:uppercase">{{ order.side }}</span>
                        <strong class="mono">{{ fmtNum(order.qty) }}</strong> × <span class="mono">{{ order.symbol }}</span> @ <strong class="mono">{{ fmtPrice(order.avg_price) }}</strong>
                        <div class="cell-secondary" style="margin:0">{{ order.fills > 1 ? order.fills + ' fills, ' : '' }}₹{{ fmtNum(order.value, 2) }}</div>
                    </div>
                </div>

                <FormSelect label="Portfolio bucket" name="bucket_id" :req="true" cls="col-12" v-model="model.bucket_id" :options="buckets" opt_id="id" opt_name="name" select_name="Choose a bucket" :disabled="loading" />

                <div v-if="preview" class="col-12">
                    <div v-if="preview.error" class="pf-alert pf-alert-bad mb-0"><i class="bi bi-x-circle-fill"></i><div>{{ preview.error }}</div></div>
                    <table v-else class="pa-preview">
                        <thead><tr><th></th><th class="text-end">Quantity</th><th class="text-end">Avg price</th><th class="text-end">Invested</th></tr></thead>
                        <tbody>
                            <tr>
                                <td>Now</td>
                                <template v-if="preview.before">
                                    <td class="text-num">{{ fmtNum(preview.before.qty) }}</td><td class="text-num">{{ fmtPrice(preview.before.avg) }}</td><td class="text-num">₹{{ fmtNum(preview.before.qty * preview.before.avg, 0) }}</td>
                                </template>
                                <td v-else colspan="3" class="text-muted text-end">not in this bucket</td>
                            </tr>
                            <tr class="pa-after">
                                <td>After</td>
                                <td v-if="preview.removed" colspan="3" class="text-end text-danger fw-semibold">sold in full — removed from the bucket</td>
                                <template v-else>
                                    <td class="text-num">{{ fmtNum(preview.after.qty) }}</td><td class="text-num">{{ fmtPrice(preview.after.avg) }}</td><td class="text-num">₹{{ fmtNum(preview.after.qty * preview.after.avg, 0) }}</td>
                                </template>
                            </tr>
                        </tbody>
                    </table>
                    <p v-if="preview.created" class="text-muted mt-2 mb-0" style="font-size:12px">{{ order.symbol }} is not in this bucket yet, so it will be added.</p>
                </div>

                <p class="col-12 text-muted mb-0" style="font-size:12px">
                    The change is logged (see the <strong>Portfolio log</strong> tab) and the order is marked <strong>Adjusted</strong>. You can undo it from there.
                    A buy re-works the average price; a sell keeps it.
                </p>
            </div>
        </form>

        <template #footer>
            <div class="d-flex gap-2">
                <button type="submit" form="adjustForm" class="aside-btn-primary" :disabled="loading || !preview || !!preview.error">{{ loading ? 'Applying…' : 'Apply to bucket' }}</button>
                <button type="button" class="aside-btn-cancel" :disabled="loading" @click="emit('close')">Cancel</button>
            </div>
        </template>
    </Aside>
</template>

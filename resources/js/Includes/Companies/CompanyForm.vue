<script setup>
import { ref, watch } from 'vue';
import { useForm } from 'vee-validate';
import DBService from '@/Service/Utils/DBService.js';

// Add / edit ONE company. Everything here is shared by every watchlist, portfolio bucket and trade that uses the company.
const props = defineProps({
    show:    { type: Boolean, required: true },
    company: { type: Object,  default: null },   // null = add
});

const emit = defineEmits(['close', 'saved']);

const { handleSubmit, resetForm } = useForm();

const loading = ref(false);
const model   = ref({});

const exchangeOptions = [
    { value: 'NSE', label: 'NSE' },
    { value: 'BSE', label: 'BSE' },
];

watch(() => props.show, (val) => {
    if (!val) return;
    resetForm();
    const c = props.company;
    model.value = c
        ? { id: c.id, symbol: c.symbol, exchange: c.exchange, zerodha_symbol: c.zerodha_symbol || '', name: c.name || '', sector: c.sector || '', industry: c.industry || '', isin: c.isin || '', listing_date: c.listing_date || '' }
        : { symbol: '', exchange: 'NSE', zerodha_symbol: '', name: '', sector: '', industry: '', isin: '', listing_date: '' };
});

const submit = handleSubmit(() => {
    loading.value = true;
    DBService.postData('/api/companies/save', model.value).then((data) => {
        loading.value = false;
        if (data.success) {
            emit('saved', data.company);
            emit('close');
        } else {
            alert(data.message);
        }
    });
});
</script>

<template>
    <Aside :show="show" :title="company ? 'Edit Company' : 'Add Company'" subtitle="Shared by every watchlist, portfolio bucket and trade that uses it" size="sm" @close="emit('close')">
        <form id="companyForm" novalidate @submit.prevent="submit()">
            <div class="row g-3">
                <FormInput label="Symbol" name="symbol" :req="true" v-model="model.symbol" cls="col-md-8" :disabled="loading" />
                <FormSelect label="Exchange" name="exchange" :req="true" cls="col-md-4" v-model="model.exchange" :options="exchangeOptions" :disabled="loading" />
                <FormInput label="Zerodha Symbol" name="zerodha_symbol" v-model="model.zerodha_symbol" placeholder="Same as Symbol if left blank" cls="col-12" :disabled="loading" />
                <FormInput label="Company Name" name="name" v-model="model.name" cls="col-12" :disabled="loading" />
                <FormInput label="Sector" name="sector" v-model="model.sector" cls="col-md-6" placeholder="e.g. Information Technology" :disabled="loading" />
                <FormInput label="Industry" name="industry" v-model="model.industry" cls="col-md-6" placeholder="e.g. IT Services" :disabled="loading" />
                <FormInput label="ISIN" name="isin" v-model="model.isin" cls="col-md-6" placeholder="e.g. INE009A01021" :disabled="loading" />
                <div class="form-group col-md-6">
                    <label>Listing Date</label>
                    <input v-model="model.listing_date" type="date" class="form-control" :disabled="loading" />
                </div>
                <p class="col-12 text-muted mb-0" style="font-size:12px">
                    The Zerodha symbol is what Kite is asked for (LTP, candles). Changing the exchange or Zerodha symbol clears the saved instrument token — it is fetched again automatically.
                </p>
            </div>
        </form>

        <template #footer>
            <div class="d-flex gap-2">
                <button type="submit" form="companyForm" class="aside-btn-primary" :disabled="loading">{{ loading ? 'Saving…' : 'Save' }}</button>
                <button type="button" class="aside-btn-cancel" :disabled="loading" @click="emit('close')">Cancel</button>
            </div>
        </template>
    </Aside>
</template>

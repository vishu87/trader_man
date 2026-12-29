<script setup>
import { openCompany } from '@/Service/Utils/CompanyDetail.js';

// A symbol that opens the company-details popup (ratings, AI review, report, edit, charts). Use it wherever a symbol is shown:
//   <SymbolLink :symbol="row.symbol" :exchange="row.exchange" :com-id="row.com_id" />
// The default slot replaces the shown text.
const props = defineProps({
    symbol:   { type: String, default: '' },
    exchange: { type: String, default: 'NSE' },
    comId:    { type: [Number, String], default: null },
});

function open(e) {
    e.preventDefault();
    e.stopPropagation();
    openCompany({ comId: props.comId ? Number(props.comId) : null, symbol: props.symbol, exchange: props.exchange });
}
</script>

<template>
    <a href="#" class="symbol-link" title="Company details" @click="open"><slot>{{ symbol }}</slot></a>
</template>

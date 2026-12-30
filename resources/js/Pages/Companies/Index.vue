<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import DBService from '@/Service/Utils/DBService.js';
import { fmtNum, fmtDate } from '@/Service/Utils/Format.js';
import CompanyForm from '@/Includes/Companies/CompanyForm.vue';

// The central list of companies (one row per exchange listing). A change made here shows up everywhere the company is used.
const loading   = ref(false);
const loaded    = ref(false);
const companies = ref([]);
const summary   = ref({});
const total     = ref(0);
const pages     = ref(1);
const perPage   = ref(50);

const search   = ref('');
const exchange = ref('');
const missing  = ref('');
const track    = ref('');
const page     = ref(1);
const sortBy   = ref('symbol');
const sortDir  = ref('asc');

const showForm = ref(false);
const editing  = ref(null);

let searchTimer = null;
let reqId = 0;

function fetchData() {
    const mine = ++reqId;
    loading.value = true;
    return DBService.postData('/api/companies/list', {
        search: search.value, exchange: exchange.value, missing: missing.value, track: track.value, page: page.value, sort: sortBy.value, dir: sortDir.value,
    }).then((data) => {
        if (mine !== reqId) return;
        loading.value = false;
        loaded.value = true;
        if (!data.success) { alert(data.message); return; }
        companies.value = data.companies;
        summary.value = data.summary;
        total.value = data.total;
        pages.value = data.pages;
        perPage.value = data.per_page;
    });
}

onMounted(() => { fetchData(); window.addEventListener('company-updated', fetchData); });
onBeforeUnmount(() => window.removeEventListener('company-updated', fetchData));

function onSearch(q) {
    search.value = q;
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => { page.value = 1; fetchData(); }, 250);
}

function refilter() { page.value = 1; fetchData(); }
function go(p) { page.value = Math.min(Math.max(1, p), pages.value); fetchData(); }

function sort(col) {
    if (sortBy.value === col) sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    else { sortBy.value = col; sortDir.value = 'asc'; }
    page.value = 1;
    fetchData();
}
const sortIcon = (col) => sortBy.value !== col ? 'bi-arrow-down-up' : (sortDir.value === 'asc' ? 'bi-sort-up' : 'bi-sort-down');

function openAdd()  { editing.value = null; showForm.value = true; }
function openEdit(c) { editing.value = c; showForm.value = true; }

const filtered = computed(() => !!(search.value || exchange.value || missing.value || track.value));
const COLS = 12;
</script>

<template>
    <PageHeader title="Companies" subtitle="The central list — Zerodha symbol, name, ISIN and listing date are kept here only" placeholder="Search symbol, name or ISIN…" @search="onSearch">
        <template #actions>
            <button class="btn-new-filing" @click="openAdd"><i class="bi bi-plus-lg me-1"></i> Add Company</button>
        </template>
    </PageHeader>

    <div class="page-canvas">
        <div class="pf-summary">
            <div class="pf-stat"><div class="pf-stat-label">Companies</div><div class="pf-stat-value">{{ fmtNum(summary.all) }}</div><div class="pf-stat-sub">{{ fmtNum(summary.nse) }} NSE · {{ fmtNum(summary.bse) }} BSE</div></div>
            <div class="pf-stat"><div class="pf-stat-label">No name</div><div class="pf-stat-value">{{ fmtNum(summary.no_name) }}</div><div class="pf-stat-sub">company name not filled</div></div>
            <div class="pf-stat"><div class="pf-stat-label">No instrument token</div><div class="pf-stat-value">{{ fmtNum(summary.no_token) }}</div><div class="pf-stat-sub">Kite has not been asked yet, or does not know them</div></div>
        </div>

        <div class="card-panel">
            <div class="pf-tabs">
                <span class="fw-semibold ms-2">{{ fmtNum(total) }} {{ filtered ? 'match' : 'companies' }}</span>
                <span class="pf-tab-spacer"></span>
                <select v-model="exchange" class="form-select form-select-sm zt-filter" @change="refilter">
                    <option value="">NSE &amp; BSE</option>
                    <option value="NSE">NSE</option>
                    <option value="BSE">BSE</option>
                </select>
 <select v-model="track" class="form-select form-select-sm zt-filter" title="Companies included in the weekly AI technical review" @change="refilter">
                    <option value="">AI tracking: any</option>
                    <option value="on">AI tracking: on</option>
                    <option value="off">AI tracking: off</option>
                </select>
                <select v-model="missing" class="form-select form-select-sm zt-filter" @change="refilter">
                    <option value="">Any details</option>
                    <option value="name">Name missing</option>
                    <option value="isin">ISIN missing</option>
                    <option value="listing_date">Listing date missing</option>
                    <option value="token">Token missing</option>
                </select>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="th-sort" :class="{ sorted: sortBy === 'symbol' }" style="min-width:140px" @click="sort('symbol')">Symbol <i class="bi" :class="sortIcon('symbol')"></i></th>
                            <th>Zerodha symbol</th>
                            <th class="th-sort" :class="{ sorted: sortBy === 'name' }" style="min-width:200px" @click="sort('name')">Name <i class="bi" :class="sortIcon('name')"></i></th>
                            <th class="th-sort" :class="{ sorted: sortBy === 'sector' }" @click="sort('sector')">Sector <i class="bi" :class="sortIcon('sector')"></i></th>
                            <th class="th-sort text-end" :class="{ sorted: sortBy === 'overall_rating' }" title="AI ratings: financial / technical, and overall" @click="sort('overall_rating')">AI rating <i class="bi" :class="sortIcon('overall_rating')"></i></th>
                            <th class="th-sort" :class="{ sorted: sortBy === 'ai_reviewed_at' }" @click="sort('ai_reviewed_at')">Reviewed <i class="bi" :class="sortIcon('ai_reviewed_at')"></i></th>
                            <th>ISIN</th>
                            <th class="th-sort" :class="{ sorted: sortBy === 'listing_date' }" @click="sort('listing_date')">Listed <i class="bi" :class="sortIcon('listing_date')"></i></th>
                            <th class="text-end">Token</th>
                            <th>Yellow W / M</th>
                            <th>Used in</th>
                            <th style="width:90px"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!loaded"><td :colspan="COLS" class="text-center py-5 text-muted"><span class="spinner-border spinner-border-sm me-2"></span> Loading…</td></tr>
                        <tr v-else-if="!companies.length"><td :colspan="COLS" class="text-center py-5 text-muted">{{ filtered ? 'No company matches these filters' : 'No companies yet' }}</td></tr>
                        <template v-else><tr v-for="c in companies" :key="c.id" :style="loading ? 'opacity:.6' : ''">
                            <td>
                                <SymbolLink class="cell-primary mono" :symbol="c.symbol" :exchange="c.exchange" :com-id="c.id" />
                                <div class="cell-secondary mono" :class="{ 'text-primary': c.exchange !== 'NSE' }">{{ c.exchange }}</div>
                            </td>
                            <td class="mono"><span :class="{ 'text-warning': c.zerodha_symbol !== c.symbol }">{{ c.zerodha_symbol }}</span></td>
                            <td>{{ c.name || '—' }}</td>
                            <td>{{ c.sector || '—' }}<div v-if="c.industry" class="cell-secondary">{{ c.industry }}</div></td>
                            <td class="text-num text-nowrap">
                                <template v-if="c.overall_rating !== null">
                                    <b>{{ c.overall_rating.toFixed(1) }}</b>
                                    <div class="cell-secondary" style="margin:0">F {{ c.financial_rating === null ? '—' : c.financial_rating.toFixed(1) }} · T {{ c.technical_rating === null ? '—' : c.technical_rating.toFixed(1) }}</div>
                                </template>
                                <span v-else class="text-muted">—</span>
                            </td>
                            <td class="text-nowrap">{{ c.ai_reviewed_at ? fmtDate(c.ai_reviewed_at.slice(0, 10)) : '—' }}</td>
                            <td class="mono">{{ c.isin || '—' }}</td>
                            <td class="text-nowrap">{{ c.listing_date ? fmtDate(c.listing_date) : '—' }}</td>
                            <td class="text-num mono">{{ c.instrument_token || '—' }}</td>
                            <td>
                                <span v-if="c.yellow_weekly" class="status-chip chip-yellow me-1">W</span>
                                <span v-if="c.yellow_monthly" class="status-chip chip-yellow">M</span>
                                <span v-if="!c.yellow_weekly && !c.yellow_monthly" class="text-muted">—</span>
                            </td>
                            <td>
                                <span v-if="c.watchlists" class="status-chip chip-neutral me-1" title="Watchlist rows">Watchlist {{ c.watchlists }}</span>
                                <span v-if="c.holdings" class="status-chip chip-neutral me-1" title="Portfolio holdings">Portfolio {{ c.holdings }}</span>
                                <span v-if="c.trades" class="status-chip chip-neutral me-1" title="Trades">Trades {{ c.trades }}</span>
                                <span v-if="c.has_candles" class="status-chip chip-green" title="Candles are synced">Candles</span>
                                <span v-if="!c.watchlists && !c.holdings && !c.trades && !c.has_candles" class="text-muted">—</span>
                            </td>
                            <td class="text-end text-nowrap"><TrackToggle class="me-1" :com-id="c.id" v-model="c.ai_track" /><button class="tbl-icon-btn" title="Edit company" @click="openEdit(c)"><i class="bi bi-pencil"></i></button></td>
                        </tr></template>
                    </tbody>
                </table>
            </div>

            <div v-if="pages > 1" class="d-flex align-items-center justify-content-between p-3">
                <span class="text-muted" style="font-size:12.5px">Page {{ page }} of {{ pages }}</span>
                <div class="d-flex gap-2">
                    <button class="btn-secondary-sm" :disabled="page <= 1 || loading" @click="go(page - 1)"><i class="bi bi-chevron-left"></i> Previous</button>
                    <button class="btn-secondary-sm" :disabled="page >= pages || loading" @click="go(page + 1)">Next <i class="bi bi-chevron-right"></i></button>
                </div>
            </div>
        </div>
    </div>

    <CompanyForm :show="showForm" :company="editing" @close="showForm = false" @saved="fetchData" />
</template>

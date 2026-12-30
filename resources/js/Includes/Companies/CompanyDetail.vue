<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue';
import DBService from '@/Service/Utils/DBService.js';
import { fmtDate } from '@/Service/Utils/Format.js';
import { companyDetail, closeCompany } from '@/Service/Utils/CompanyDetail.js';
import CompanyForm from '@/Includes/Companies/CompanyForm.vue';
import ChartPopup from '@/Includes/Charts/ChartPopup.vue';
import RatingHistory from '@/Includes/Companies/RatingHistory.vue';

// The company-details popup. The financial and the technical review are separate: each has its own rating, date, report and buttons
// (Review with AI = API, Copy prompt + Paste answer = ChatGPT / Claude in a browser). Financial is manual; technical also runs weekly for
// the companies you track. Mounted once for the whole app (see app.js).
const loading = ref(false);
const data    = ref(null);
const error   = ref('');
let polls = {};

const company = computed(() => data.value ? data.value.company : null);
const keyOk   = computed(() => data.value ? data.value.ai.key_set : true);
const MODES = ['financial', 'technical'];

// per kind: running / note / paste panel
const ui = ref({
    financial: { running: false, note: '', ok: false, paste: false, text: '', src: 'chatgpt', busy: false, prompt: '' },
    technical: { running: false, note: '', ok: false, paste: false, text: '', src: 'chatgpt', busy: false, prompt: '' },
});
const resetUi = () => MODES.forEach(m => { ui.value[m] = { running: false, note: '', ok: false, paste: false, text: '', src: 'chatgpt', busy: false, prompt: '' }; });

const ref_ = () => companyDetail.comId ? { com_id: companyDetail.comId } : { symbol: companyDetail.symbol, exchange: companyDetail.exchange };
function stopPolls() { Object.values(polls).forEach(clearInterval); polls = {}; }

function load(quiet = false) {
    if (!quiet) { loading.value = true; error.value = ''; }
    return DBService.postData('/api/companies/detail', ref_()).then((res) => {
        loading.value = false;
        if (!res.success) { error.value = res.message; data.value = null; return; }
        data.value = res;
        companyDetail.comId = res.company.id;
        MODES.forEach((m) => {
            const st = res.states[m];
            if (st && st.state === 'running') startPolling(m);
            else if (st && st.state === 'error' && !quiet) ui.value[m].note = st.message;
        });
    });
}

watch(() => companyDetail.version, () => {
    if (!companyDetail.show) return;
    stopPolls(); resetUi(); data.value = null;
    load();
});
watch(() => companyDetail.show, (v) => { if (!v) stopPolls(); });
onBeforeUnmount(stopPolls);

function startPolling(mode) {
    ui.value[mode].running = true; ui.value[mode].note = '';
    if (polls[mode]) clearInterval(polls[mode]);
    polls[mode] = setInterval(() => {
        DBService.postData('/api/companies/review-status', { ...ref_(), mode }).then((res) => {
            const st = res && res.state;
            if (st && st.state === 'running') return;
            clearInterval(polls[mode]); delete polls[mode];
            ui.value[mode].running = false;
            if (st && st.state === 'error') ui.value[mode].note = st.message;
            load(true);
            window.dispatchEvent(new CustomEvent('company-updated'));
        });
    }, 5000);
}

function startReview(mode) {
    ui.value[mode].note = '';
    DBService.postData('/api/companies/review', { ...ref_(), mode }).then((res) => {
        if (!res.success) { ui.value[mode].note = res.message; return; }
        startPolling(mode);
    });
}

function copyPrompt(mode) {
    const u = ui.value[mode];
    u.note = ''; u.ok = false; u.prompt = '';
    DBService.postData('/api/companies/review-prompt', { ...ref_(), mode }).then((res) => {
        if (!res.success) { u.note = res.message; return; }
        const manual = () => { u.prompt = res.prompt; u.paste = true; u.note = 'Could not copy automatically — select the text below and copy it.'; };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(res.prompt).then(() => { u.ok = true; u.paste = true; u.note = 'Prompt copied — paste it into ChatGPT or Claude' + (mode === 'financial' ? ' (with web search / research on)' : '') + ', then paste the answer back here.'; }, manual);
        } else manual();
    });
}

function saveAnswer(mode) {
    const u = ui.value[mode];
    if (!u.text.trim()) { u.note = 'Paste the AI answer first'; u.ok = false; return; }
    u.busy = true; u.note = ''; u.ok = false;
    DBService.postData('/api/companies/review-import', { ...ref_(), mode, text: u.text, source: u.src }).then((res) => {
        u.busy = false;
        if (!res.success) { u.note = res.message; return; }
        u.text = ''; u.prompt = ''; u.paste = false;
        load(true);
        window.dispatchEvent(new CustomEvent('company-updated'));
    });
}

// ─── Related popups ──────────────────────────────────────────────────

const showForm = ref(false);
const showChart = ref(false);
const chartItems = computed(() => company.value ? [{ exchange: company.value.exchange, symbol: company.value.symbol }] : []);
function onEdited() { load(true); window.dispatchEvent(new CustomEvent('company-updated')); }
function onTrack() { window.dispatchEvent(new CustomEvent('company-updated')); }

// ─── Showing ─────────────────────────────────────────────────────────

const tone = (v) => v === null || v === undefined ? 'chip-neutral' : v >= 7 ? 'chip-green' : v >= 5 ? 'chip-amber' : 'chip-red';
const rate = (v) => v === null || v === undefined ? '—' : Number(v).toFixed(1);
const when = (s) => s ? fmtDate(s.slice(0, 10)) + ' ' + s.slice(11, 16) : 'never';
const verdictTone = (v) => ({ 'Attractive': 'chip-green', 'Gradual Accumulation': 'chip-green', 'Watchlist': 'chip-amber', 'Avoid': 'chip-red' }[v] || 'chip-neutral');
const reportUrl = (id, kind, rid = null) => `/companies/${id}/report?` + (rid ? `review=${rid}` : `kind=${kind}`);
const FIN_CARD  = [['Business quality', 'business_quality'], ['Financial risk', 'financial_risk'], ['Valuation', 'valuation_status'], ['Fair value', 'fair_value'], ['Horizon', 'horizon']];
const TECH_CARD = [['Trend', 'technical_trend'], ['Accumulation zone', 'accumulation_zone'], ['Breakout entry', 'breakout_entry'], ['Invalidation', 'invalidation']];
const card = (rows, sc) => rows.filter(([, k]) => sc && sc[k]);
const label = (k) => k.replace(/_/g, ' ');
const bandOf = (v) => v === null || v === undefined ? '' : v >= 9 ? 'Exceptional' : v >= 8 ? 'Very strong' : v >= 7 ? 'Good' : v >= 6 ? 'Moderate' : v >= 5 ? 'Weak' : 'High risk';
</script>

<template>
    <Aside :show="companyDetail.show" :title="company ? company.symbol : (companyDetail.symbol || 'Company')" :subtitle="company ? (company.name || company.exchange) : ''" size="lg" @close="closeCompany()">
        <div v-if="loading" class="text-center text-muted py-5"><span class="spinner-border spinner-border-sm me-2"></span> Loading…</div>
        <div v-else-if="error" class="trade-note warn">{{ error }}</div>

        <template v-else-if="company">
            <!-- who -->
            <div class="cd-meta">
                <span class="status-chip chip-neutral mono">{{ company.exchange }}:{{ company.symbol }}</span>
                <span v-if="company.sector" class="status-chip chip-neutral">{{ company.sector }}</span>
                <span v-if="company.industry" class="status-chip chip-neutral">{{ company.industry }}</span>
                <span v-if="company.isin" class="status-chip chip-neutral mono">{{ company.isin }}</span>
                <span v-if="company.listing_date" class="status-chip chip-neutral">Listed {{ fmtDate(company.listing_date) }}</span>
            </div>
            <div class="cd-meta" style="margin-top:6px">
                <span v-for="b in company.trade_buckets" :key="b" class="status-chip chip-green" title="In your Trades, in this bucket">Trade · {{ b }}</span>
                <span v-if="company.holdings" class="status-chip chip-neutral">Portfolio {{ company.holdings }}</span>
                <span v-if="company.watchlists" class="status-chip chip-neutral">Watchlist {{ company.watchlists }}</span>
                <span v-if="company.signals" class="status-chip chip-neutral">{{ company.signals }} ChartInk signal{{ company.signals === 1 ? '' : 's' }}</span>
                <span v-if="!company.candles" class="status-chip chip-red" title="The technical review needs candles — sync them first">no candles</span>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2 my-3">
                <TrackToggle :com-id="company.id" v-model="company.ai_track" :label="true" @update:model-value="onTrack" />
                <span class="text-muted" style="font-size:12px">{{ company.ai_track ? 'A technical review runs every week.' : 'Track to include it in the weekly technical review.' }}</span>
                <span class="ms-auto d-flex gap-2">
                    <button class="btn-secondary-sm" @click="showChart = true"><i class="bi bi-bar-chart-line"></i> Charts</button>
                    <button class="btn-secondary-sm" @click="showForm = true"><i class="bi bi-pencil"></i> Edit details</button>
                </span>
            </div>
            <div v-if="!keyOk" class="trade-note warn mb-2">Add OPENAI_API_KEY to .env to enable the “Review with AI” buttons — Copy prompt / Paste answer work without it.</div>

            <!-- current ratings -->
            <div class="cd-ratings">
                <div class="cd-rating"><div class="cd-rating-l">Financial</div><div class="cd-rating-v">{{ rate(company.financial_rating) }}</div></div>
                <div class="cd-rating"><div class="cd-rating-l">Technical</div><div class="cd-rating-v">{{ rate(company.technical_rating) }}</div></div>
                <div class="cd-rating cd-rating-main">
                    <div class="cd-rating-l">Overall <span style="text-transform:none">(70% fin. + 30% tech.)</span></div><div class="cd-rating-v">{{ rate(company.overall_rating) }}</div>
                    <div class="cd-rating-b">{{ bandOf(company.overall_rating) }}</div>
                </div>
            </div>

            <!-- ═══ FINANCIAL REVIEW ═══ -->
            <div class="cd-block">
                <div class="cd-block-h">
                    <h4>Financial review</h4>
                    <span class="cd-rating-v">{{ rate(company.financial_rating) }}</span>
                    <span v-if="company.ai_verdict" class="status-chip" :class="verdictTone(company.ai_verdict)">{{ company.ai_verdict }}</span>
                    <span class="text-muted ms-auto" style="font-size:12px"><i class="bi bi-clock-history"></i> {{ when(company.ai_financial_reviewed_at) }}<template v-if="data.financial && data.financial.data_confidence"> · confidence {{ data.financial.data_confidence }}</template></span>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn-new-filing" :disabled="ui.financial.running || !keyOk" title="Web research on fundamentals — a few minutes, costs a few tens of cents" @click="startReview('financial')">
                        <span v-if="ui.financial.running" class="spinner-border spinner-border-sm me-1"></span><i v-else class="bi bi-stars me-1"></i>{{ ui.financial.running ? 'Reviewing… (a few minutes)' : 'Review with AI' }}
                    </button>
                    <button class="btn-secondary-sm" title="Copy the prompt for ChatGPT / Claude (no API cost)" @click="copyPrompt('financial')"><i class="bi bi-clipboard"></i> Copy prompt</button>
                    <button class="btn-secondary-sm" @click="ui.financial.paste = !ui.financial.paste"><i class="bi bi-box-arrow-in-down"></i> Paste answer</button>
                    <a v-if="data.financial" class="btn-secondary-sm" :href="reportUrl(company.id, 'financial')" target="_blank"><i class="bi bi-file-earmark-text"></i> Report</a>
                </div>
                <div v-if="ui.financial.paste || ui.financial.note" class="cd-paste mt-2">
                    <div v-if="ui.financial.note" class="trade-note mb-2" :class="ui.financial.ok ? '' : 'warn'" style="margin-top:0">{{ ui.financial.note }}</div>
                    <textarea v-if="ui.financial.prompt" class="form-control mono mb-2" rows="4" readonly :value="ui.financial.prompt" @focus="$event.target.select()"></textarea>
                    <template v-if="ui.financial.paste">
                        <div class="d-flex gap-2 mb-2">
                            <select v-model="ui.financial.src" class="form-select form-select-sm" style="width:auto"><option value="chatgpt">From ChatGPT</option><option value="claude">From Claude</option><option value="other">From another AI</option></select>
                            <button class="btn-new-filing" :disabled="ui.financial.busy" @click="saveAnswer('financial')"><span v-if="ui.financial.busy" class="spinner-border spinner-border-sm me-1"></span>Save review</button>
                        </div>
                        <textarea v-model="ui.financial.text" class="form-control mono" rows="5" placeholder="Paste the AI's JSON answer here (the whole code block)…" :disabled="ui.financial.busy"></textarea>
                    </template>
                </div>

                <template v-if="data.financial">
                    <p v-if="data.financial.summary" class="mt-3 mb-2" style="font-size:13px">{{ data.financial.summary }}</p>
                    <table v-if="card(FIN_CARD, data.financial.scorecard).length" class="table table-sm cd-table mb-2"><tbody>
                        <tr v-for="[l, k] in card(FIN_CARD, data.financial.scorecard)" :key="k"><td class="text-muted" style="width:34%">{{ l }}</td><td>{{ data.financial.scorecard[k] }}</td></tr>
                    </tbody></table>
                    <div class="row g-3">
                        <div class="col-md-6" v-if="(data.financial.scorecard.positives || []).length"><div class="cd-sec">Positives</div><ul class="cd-list"><li v-for="x in data.financial.scorecard.positives" :key="x">{{ x }}</li></ul></div>
                        <div class="col-md-6" v-if="(data.financial.scorecard.concerns || []).length"><div class="cd-sec">Concerns</div><ul class="cd-list"><li v-for="x in data.financial.scorecard.concerns" :key="x">{{ x }}</li></ul></div>
                    </div>
                    <div class="cd-sec">Financial scores</div>
                    <div class="row g-x-3"><div class="col-md-6" v-for="s in data.financial.financial_scores" :key="s.key"><div class="cd-score" :title="s.rationale"><span>{{ label(s.key) }}</span><b :class="tone(s.score)">{{ rate(s.score) }}</b></div></div></div>
                </template>
                <div v-else class="text-muted mt-3" style="font-size:13px">No financial review yet. It researches the business on the web (financials, balance sheet, governance, valuation) and rates it out of 10.</div>

                <template v-if="data.financial_history.length > 1">
                    <div class="cd-sec">Earlier financial reviews</div>
                    <div v-for="h in data.financial_history" :key="h.id" class="cd-hist">
                        <a :href="reportUrl(company.id, 'financial', h.id)" target="_blank">{{ when(h.created_at) }}</a>
                        <b>{{ rate(h.rating) }}</b>
                        <span v-if="h.verdict" class="text-muted">{{ h.verdict }}</span>
                        <span v-if="h.model" class="text-muted">· {{ h.model }}</span>
                        <span v-if="h.cost_usd !== null" class="text-muted" title="Estimated cost">· ~${{ h.cost_usd.toFixed(2) }}</span>
                    </div>
                </template>
            </div>

            <!-- ═══ TECHNICAL REVIEW ═══ -->
            <div class="cd-block">
                <div class="cd-block-h">
                    <h4>Technical review</h4>
                    <span class="cd-rating-v">{{ rate(company.technical_rating) }}</span>
                    <span class="text-muted ms-auto" style="font-size:12px"><i class="bi bi-clock-history"></i> {{ when(company.ai_tech_reviewed_at) }}</span>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn-new-filing" :disabled="ui.technical.running || !keyOk" :title="'From our own chart data, signals and Fib levels (' + data.ai.tech_model + ') — a few cents'" @click="startReview('technical')">
                        <span v-if="ui.technical.running" class="spinner-border spinner-border-sm me-1"></span><i v-else class="bi bi-activity me-1"></i>{{ ui.technical.running ? 'Reviewing…' : 'Review with AI' }}
                    </button>
                    <button class="btn-secondary-sm" title="Copy the prompt for ChatGPT / Claude (no API cost)" @click="copyPrompt('technical')"><i class="bi bi-clipboard"></i> Copy prompt</button>
                    <button class="btn-secondary-sm" @click="ui.technical.paste = !ui.technical.paste"><i class="bi bi-box-arrow-in-down"></i> Paste answer</button>
                    <a v-if="data.technical" class="btn-secondary-sm" :href="reportUrl(company.id, 'technical')" target="_blank"><i class="bi bi-file-earmark-text"></i> Report</a>
                </div>
                <div v-if="ui.technical.paste || ui.technical.note" class="cd-paste mt-2">
                    <div v-if="ui.technical.note" class="trade-note mb-2" :class="ui.technical.ok ? '' : 'warn'" style="margin-top:0">{{ ui.technical.note }}</div>
                    <textarea v-if="ui.technical.prompt" class="form-control mono mb-2" rows="4" readonly :value="ui.technical.prompt" @focus="$event.target.select()"></textarea>
                    <template v-if="ui.technical.paste">
                        <div class="d-flex gap-2 mb-2">
                            <select v-model="ui.technical.src" class="form-select form-select-sm" style="width:auto"><option value="chatgpt">From ChatGPT</option><option value="claude">From Claude</option><option value="other">From another AI</option></select>
                            <button class="btn-new-filing" :disabled="ui.technical.busy" @click="saveAnswer('technical')"><span v-if="ui.technical.busy" class="spinner-border spinner-border-sm me-1"></span>Save review</button>
                        </div>
                        <textarea v-model="ui.technical.text" class="form-control mono" rows="5" placeholder="Paste the AI's JSON answer here (the whole code block)…" :disabled="ui.technical.busy"></textarea>
                    </template>
                </div>

                <template v-if="data.technical">
                    <p v-if="data.technical.tech_summary.length" class="mt-3 mb-2" style="font-size:13px">{{ data.technical.tech_summary.join(' ') }}</p>
                    <table v-if="card(TECH_CARD, data.technical.scorecard).length" class="table table-sm cd-table mb-2"><tbody>
                        <tr v-for="[l, k] in card(TECH_CARD, data.technical.scorecard)" :key="k"><td class="text-muted" style="width:34%">{{ l }}</td><td>{{ data.technical.scorecard[k] }}</td></tr>
                    </tbody></table>
                    <ul v-if="data.technical.tech_bullets.length" class="cd-list mb-2"><li v-for="x in data.technical.tech_bullets" :key="x">{{ x }}</li></ul>
                    <div class="cd-sec">Technical scores</div>
                    <div class="row g-x-3"><div class="col-md-6" v-for="s in data.technical.technical_scores" :key="s.key"><div class="cd-score" :title="s.rationale"><span>{{ label(s.key) }}</span><b :class="tone(s.score)">{{ rate(s.score) }}</b></div></div></div>
                </template>
                <div v-else class="text-muted mt-3" style="font-size:13px">No technical review yet. It reads our own candles, ChartInk signals and Fib levels and rates the chart out of 10.</div>

                <div class="cd-sec">Technical rating over time</div>
                <RatingHistory :series="data.tech_series" />
            </div>
        </template>
    </Aside>

    <CompanyForm :show="showForm" :company="company" @close="showForm = false" @saved="onEdited" />
    <ChartPopup :show="showChart" :items="chartItems" :start-index="0" @close="showChart = false" />
</template>

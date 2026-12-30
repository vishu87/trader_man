<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue';
import DBService from '@/Service/Utils/DBService.js';
import { fmtDate } from '@/Service/Utils/Format.js';
import { companyDetail, closeCompany } from '@/Service/Utils/CompanyDetail.js';
import CompanyForm from '@/Includes/Companies/CompanyForm.vue';
import ChartPopup from '@/Includes/Charts/ChartPopup.vue';

// The company-details popup: who it is, the AI ratings (financial / technical / overall), a scorecard, the full report and the
// buttons to review it with AI, edit its details and open its charts. Mounted once for the whole app (see app.js).
const loading = ref(false);
const data    = ref(null);       // { company, review, history, state, ai }
const error   = ref('');
const running = ref(false);
const runNote = ref('');
let poll = null;

const company = computed(() => data.value ? data.value.company : null);
const review  = computed(() => data.value ? data.value.review : null);
const keyOk   = computed(() => data.value ? data.value.ai.key_set : true);

const ref_ = () => companyDetail.comId
    ? { com_id: companyDetail.comId }
    : { symbol: companyDetail.symbol, exchange: companyDetail.exchange };

function stopPoll() { if (poll) { clearInterval(poll); poll = null; } }

function load(quiet = false) {
    if (!quiet) { loading.value = true; error.value = ''; }
    return DBService.postData('/api/companies/detail', ref_()).then((res) => {
        loading.value = false;
        if (!res.success) { error.value = res.message; data.value = null; return; }
        data.value = res;
        companyDetail.comId = res.company.id;
        const st = res.state;
        if (st && st.state === 'running') startPolling();
        else if (st && st.state === 'error' && !quiet) runNote.value = st.message;
    });
}

watch(() => companyDetail.version, () => {
    if (!companyDetail.show) return;
    stopPoll();
    data.value = null; running.value = false; runNote.value = ''; showPaste.value = false; pasteNote.value = ''; promptText.value = ''; pasteText.value = '';
    load();
});
watch(() => companyDetail.show, (v) => { if (!v) stopPoll(); });
onBeforeUnmount(stopPoll);

function startPolling() {
    running.value = true;
    runNote.value = '';
    stopPoll();
    poll = setInterval(() => {
        DBService.postData('/api/companies/review-status', ref_()).then((res) => {
            const st = res && res.state;
            if (st && st.state === 'running') return;
            stopPoll();
            running.value = false;
            if (st && st.state === 'error') runNote.value = st.message;
            load(true);
        });
    }, 5000);
}

function startReview(mode = 'full') {
    runNote.value = '';
    DBService.postData('/api/companies/review', { ...ref_(), mode }).then((res) => {
        if (!res.success) { runNote.value = res.message; return; }
        startPolling();
    });
}

// ─── Manual route: copy the prompt into ChatGPT / Claude, paste the answer back (no API, no cost) ───

const showPaste  = ref(false);
const pasteText  = ref('');
const pasteSrc   = ref('chatgpt');
const pasteBusy  = ref(false);
const pasteNote  = ref('');
const pasteOk    = ref(false);
const promptText = ref('');          // shown only when the browser refuses to copy

function copyPrompt() {
    pasteNote.value = ''; pasteOk.value = false; promptText.value = '';
    DBService.postData('/api/companies/review-prompt', ref_()).then((res) => {
        if (!res.success) { pasteNote.value = res.message; return; }
        const done = () => { pasteOk.value = true; pasteNote.value = 'Prompt copied — paste it into ChatGPT or Claude (with web search / research on), then paste the answer back here.'; showPaste.value = true; };
        if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(res.prompt).then(done, () => { promptText.value = res.prompt; showPaste.value = true; pasteNote.value = 'Could not copy automatically — select the text below and copy it.'; });
        else { promptText.value = res.prompt; showPaste.value = true; pasteNote.value = 'Could not copy automatically — select the text below and copy it.'; }
    });
}

function saveAnswer() {
    if (!pasteText.value.trim()) { pasteNote.value = 'Paste the AI answer first'; pasteOk.value = false; return; }
    pasteBusy.value = true; pasteNote.value = ''; pasteOk.value = false;
    DBService.postData('/api/companies/review-import', { ...ref_(), text: pasteText.value, source: pasteSrc.value }).then((res) => {
        pasteBusy.value = false;
        if (!res.success) { pasteNote.value = res.message; return; }
        pasteText.value = ''; promptText.value = ''; showPaste.value = false;
        runNote.value = '';
        load(true);
        window.dispatchEvent(new CustomEvent('company-updated'));
    });
}

// ─── Related popups ──────────────────────────────────────────────────

const showForm = ref(false);
const showChart = ref(false);
const chartItems = computed(() => company.value ? [{ exchange: company.value.exchange, symbol: company.value.symbol }] : []);
function onEdited() { load(true); window.dispatchEvent(new CustomEvent('company-updated')); }

// ─── Showing ─────────────────────────────────────────────────────────

const tone = (v) => v === null || v === undefined ? 'chip-neutral' : v >= 7 ? 'chip-green' : v >= 5 ? 'chip-amber' : 'chip-red';
const rate = (v) => v === null || v === undefined ? '—' : Number(v).toFixed(1);
const when = (s) => s ? fmtDate(s.slice(0, 10)) + ' ' + s.slice(11, 16) : 'never';
const SCORECARD = [['Business quality', 'business_quality'], ['Financial risk', 'financial_risk'], ['Valuation', 'valuation_status'], ['Technical trend', 'technical_trend'],
                   ['Fair value', 'fair_value'], ['Accumulation zone', 'accumulation_zone'], ['Breakout entry', 'breakout_entry'], ['Invalidation', 'invalidation'], ['Horizon', 'horizon']];
const verdictTone = (v) => ({ 'Attractive': 'chip-green', 'Gradual Accumulation': 'chip-green', 'Watchlist': 'chip-amber', 'Avoid': 'chip-red' }[v] || 'chip-neutral');
const reportUrl = (id, rid = null) => `/companies/${id}/report` + (rid ? `?review=${rid}` : '');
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
                <span v-if="!company.candles" class="status-chip chip-red" title="Technical analysis needs candles — sync them first">no candles</span>
            </div>

            <!-- actions -->
            <div class="d-flex flex-wrap gap-2 my-3">
                <button class="btn-new-filing" :disabled="running || !keyOk" :title="keyOk ? 'Research the fundamentals on the web and rate the stock (takes a few minutes)' : 'OPENAI_API_KEY is not set in .env'" @click="startReview('full')">
                    <span v-if="running" class="spinner-border spinner-border-sm me-1"></span><i v-else class="bi bi-stars me-1"></i>
                    {{ running ? 'Reviewing… (a few minutes)' : (review ? 'Full review again' : 'Review with AI') }}
                </button>
                <button v-if="review && company.ai_full_reviewed_at" class="btn-secondary-sm" :disabled="running || !keyOk" :title="'Cheap refresh of the technical rating from our own chart data (no web research, ' + data.ai.tech_model + ') — the financial rating stays as it is'" @click="startReview('technical')">
                    <i class="bi bi-activity"></i> Refresh technical
                </button>
                <button class="btn-secondary-sm" title="Copy a ready prompt to use in ChatGPT / Claude in your browser — no API cost" @click="copyPrompt"><i class="bi bi-clipboard"></i> Copy prompt</button>
                <button class="btn-secondary-sm" title="Paste the answer from ChatGPT / Claude" @click="showPaste = !showPaste"><i class="bi bi-box-arrow-in-down"></i> Paste answer</button>
                <a v-if="review" class="btn-secondary-sm" :href="reportUrl(company.id)" target="_blank"><i class="bi bi-file-earmark-text"></i> Full report</a>
                <button class="btn-secondary-sm" @click="showChart = true"><i class="bi bi-bar-chart-line"></i> Charts</button>
                <button class="btn-secondary-sm" @click="showForm = true"><i class="bi bi-pencil"></i> Edit details</button>
            </div>
            <div v-if="!keyOk" class="trade-note warn mb-2">Add OPENAI_API_KEY to .env to enable the API button — or use Copy prompt / Paste answer with ChatGPT or Claude.</div>
            <div v-if="showPaste || pasteNote" class="cd-paste">
                <div v-if="pasteNote" class="trade-note mb-2" :class="pasteOk ? '' : 'warn'" style="margin-top:0">{{ pasteNote }}</div>
                <textarea v-if="promptText" class="form-control mono mb-2" rows="5" readonly :value="promptText" @focus="$event.target.select()"></textarea>
                <template v-if="showPaste">
                    <div class="d-flex gap-2 mb-2">
                        <select v-model="pasteSrc" class="form-select form-select-sm" style="width:auto" title="Which AI wrote it">
                            <option value="chatgpt">From ChatGPT</option>
                            <option value="claude">From Claude</option>
                            <option value="other">From another AI</option>
                        </select>
                        <button class="btn-new-filing" :disabled="pasteBusy" @click="saveAnswer"><span v-if="pasteBusy" class="spinner-border spinner-border-sm me-1"></span>Save review</button>
                    </div>
                    <textarea v-model="pasteText" class="form-control mono" rows="6" placeholder="Paste the AI's JSON answer here (the whole code block)…" :disabled="pasteBusy"></textarea>
                </template>
            </div>
            <div v-if="runNote" class="trade-note warn mb-2">{{ runNote }}</div>

            <!-- ratings -->
            <div class="cd-ratings">
                <div class="cd-rating"><div class="cd-rating-l">Financial</div><div class="cd-rating-v">{{ rate(company.financial_rating) }}</div></div>
                <div class="cd-rating"><div class="cd-rating-l">Technical</div><div class="cd-rating-v">{{ rate(company.technical_rating) }}</div></div>
                <div class="cd-rating cd-rating-main">
                    <div class="cd-rating-l">Overall</div><div class="cd-rating-v">{{ rate(company.overall_rating) }}</div>
                    <div v-if="review" class="cd-rating-b">{{ review.band }}</div>
                </div>
            </div>
            <div class="cd-reviewed">
                <i class="bi bi-clock-history"></i> Last AI review: <b>{{ when(company.ai_reviewed_at) }}</b>
                <span v-if="company.ai_full_reviewed_at && company.ai_full_reviewed_at !== company.ai_reviewed_at" class="text-muted"> · last full review {{ when(company.ai_full_reviewed_at) }}</span>
                <span v-if="company.ai_verdict" class="status-chip ms-2" :class="verdictTone(company.ai_verdict)">{{ company.ai_verdict }}</span>
                <span v-if="review && review.data_confidence" class="text-muted ms-2">data confidence: {{ review.data_confidence }}</span>
            </div>

            <div v-if="!review" class="text-muted my-4" style="font-size:13px">
                No AI review yet. “Review with AI” researches the company's fundamentals on the web, combines them with this system's own chart data, ChartInk signals and Fib levels, and stores a financial rating, a technical rating and a full report.
            </div>

            <template v-else>
                <p v-if="review.summary" class="mt-3" style="font-size:13px">{{ review.summary }}</p>

                <div class="cd-sec">Scorecard</div>
                <table class="table table-sm cd-table">
                    <tbody>
                        <tr v-for="[label, k] in SCORECARD" :key="k"><td class="text-muted" style="width:34%">{{ label }}</td><td>{{ review.scorecard[k] || '—' }}</td></tr>
                    </tbody>
                </table>

                <div class="row g-3">
                    <div class="col-md-6"><div class="cd-sec">Positives</div><ul class="cd-list"><li v-for="x in review.scorecard.positives" :key="x">{{ x }}</li></ul></div>
                    <div class="col-md-6"><div class="cd-sec">Concerns</div><ul class="cd-list"><li v-for="x in review.scorecard.concerns" :key="x">{{ x }}</li></ul></div>
                </div>

                <div class="row g-3 mt-0">
                    <div class="col-md-6">
                        <div class="cd-sec">Financial scores</div>
                        <div v-for="s in review.financial_scores" :key="s.key" class="cd-score" :title="s.rationale"><span>{{ s.key.replace(/_/g, ' ') }}</span><b :class="tone(s.score)">{{ rate(s.score) }}</b></div>
                    </div>
                    <div class="col-md-6">
                        <div class="cd-sec">Technical scores</div>
                        <div v-for="s in review.technical_scores" :key="s.key" class="cd-score" :title="s.rationale"><span>{{ s.key.replace(/_/g, ' ') }}</span><b :class="tone(s.score)">{{ rate(s.score) }}</b></div>
                    </div>
                </div>

                <template v-if="data.history.length > 0">
                    <div class="cd-sec">Earlier reviews</div>
                    <div v-for="h in data.history" :key="h.id" class="cd-hist">
                        <a :href="reportUrl(company.id, h.id)" target="_blank">{{ when(h.created_at) }}</a>
                        <span class="text-muted">F {{ rate(h.financial_rating) }} · T {{ rate(h.technical_rating) }} · <b>{{ rate(h.overall_rating) }}</b></span>
                        <span v-if="h.verdict" class="text-muted">{{ h.verdict }}</span>
                        <span class="status-chip" :class="h.kind === 'technical' ? 'chip-neutral' : 'chip-green'" style="font-size:10px">{{ h.kind === 'technical' ? 'technical' : 'full' }}</span>
                        <span v-if="h.model" class="text-muted">· {{ h.model }}</span>
                        <span v-if="h.cost_usd !== null" class="text-muted" title="Estimated cost of this review">· ~${{ h.cost_usd.toFixed(2) }}</span>
                    </div>
                </template>
            </template>
        </template>
    </Aside>

    <CompanyForm :show="showForm" :company="company" @close="showForm = false" @saved="onEdited" />
    <ChartPopup :show="showChart" :items="chartItems" :start-index="0" @close="showChart = false" />
</template>

import { reactive } from 'vue';

// One company-details popup for the whole app (mounted once in app.js). Anything that shows a symbol calls openCompany(…) — usually
// through <SymbolLink> — with the company id when it has one, else the symbol (+ exchange, NSE by default).
export const companyDetail = reactive({ show: false, comId: null, symbol: '', exchange: 'NSE', version: 0 });

export function openCompany({ comId = null, symbol = '', exchange = 'NSE' } = {}) {
    if (!comId && !symbol) return;
    companyDetail.comId = comId || null;
    companyDetail.symbol = symbol || '';
    companyDetail.exchange = exchange || 'NSE';
    companyDetail.version++;
    companyDetail.show = true;
}

export function closeCompany() { companyDetail.show = false; }

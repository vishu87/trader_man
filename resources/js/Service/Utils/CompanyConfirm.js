import DBService from '@/Service/Utils/DBService.js';

// Add forms point at a company (picked from the dropdown, or typed). When the typed symbol is not a company yet the server answers
// `needs_confirm` with the question; if the user agrees the same request is sent again with create_company = 1.
// Resolves to the server's answer, or { success: false, cancelled: true } when the user said no.
export function postWithCompanyConfirm(url, payload) {
    return DBService.postData(url, payload).then((data) => {
        if (data && data.needs_confirm) {
            if (!window.confirm(data.message)) return { success: false, cancelled: true };
            return DBService.postData(url, { ...payload, create_company: 1 });
        }
        return data;
    });
}

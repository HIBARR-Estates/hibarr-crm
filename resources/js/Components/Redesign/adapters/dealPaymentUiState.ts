import type { DealPaymentUiState } from "@/Types/api/deal-payment";
import type { BadgeVariant } from "../primitives/Badge";

export function paymentUiStateLabel(uiState: DealPaymentUiState): string {
    switch (uiState) {
        case "pending_payment":
            return "Pending payment";
        case "cash_pending":
            return "Cash pending confirmation";
        case "bank_transfer_pending":
            return "Bank transfer pending review";
        case "processing_online":
            return "Processing online payment";
        case "paid_online":
            return "Paid online";
        case "confirmed":
            return "Confirmed";
        case "failed":
            return "Failed";
        case "invalidated":
            return "Cancelled";
        default:
            return "Unknown";
    }
}

/** Lang key for a payment state — render with `t()`; `paymentUiStateLabel` stays the English source. */
export function paymentUiStateLabelKey(uiState: DealPaymentUiState): string {
    switch (uiState) {
        case "pending_payment":
        case "bank_transfer_pending":
        case "processing_online":
        case "paid_online":
        case "confirmed":
        case "failed":
        case "invalidated":
            return `pages.payment_requests.document.states.${uiState}`;
        case "cash_pending":
            return "pages.deals.view.payment.state_cash_pending";
        default:
            return "pages.deals.view.payment.state_unknown";
    }
}

export function paymentUiStateBadgeVariant(uiState: DealPaymentUiState): BadgeVariant {
    switch (uiState) {
        case "pending_payment":
            return "amber";
        case "cash_pending":
            return "navy";
        case "bank_transfer_pending":
            return "blue";
        case "processing_online":
            return "navy";
        case "paid_online":
            return "green";
        case "confirmed":
            return "green";
        case "failed":
            return "red";
        case "invalidated":
            return "gray";
        default:
            return "gray";
    }
}

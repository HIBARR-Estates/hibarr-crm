/**
 * Turns a failed automation request into the lines a person can act on.
 *
 * Laravel answers a rejected save with HTTP 422 and `{ message, errors }`, where
 * `message` is only a generic "The given data was invalid." and the useful text
 * (naming the step and what to do) lives in `errors`. Reading `message` alone is
 * what made a rejected save look like it failed for no reason.
 */

export interface AutomationErrorInfo {
    /** Every distinct, human-readable reason, in the order the server listed them. */
    lines: string[];
    /** True when the server rejected the form (HTTP 422) rather than failing outright. */
    isValidation: boolean;
}

interface ErrorResponseLike {
    response?: {
        status?: number;
        data?: {
            message?: unknown;
            errors?: unknown;
        };
    };
}

export function describeAutomationError(error: unknown, fallback: string): AutomationErrorInfo {
    const response = (error as ErrorResponseLike | undefined)?.response;
    const data = response?.data;
    const lines: string[] = [];

    const errors = data?.errors;
    if (errors && typeof errors === "object") {
        for (const value of Object.values(errors as Record<string, unknown>)) {
            const messages = Array.isArray(value) ? value : [value];
            for (const message of messages) {
                if (typeof message === "string" && message.trim() && !lines.includes(message.trim())) {
                    lines.push(message.trim());
                }
            }
        }
    }

    if (lines.length === 0) {
        const message = data?.message;
        lines.push(typeof message === "string" && message.trim() ? message.trim() : fallback);
    }

    return { lines, isValidation: response?.status === 422 && lines.length > 0 };
}

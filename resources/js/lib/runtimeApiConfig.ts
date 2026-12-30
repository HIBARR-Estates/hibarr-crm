/**
 * API settings Laravel prints into the page (App\Support\BrowserApiConfig).
 * They win over the build-time MIX_* values, so one build works everywhere.
 */
export interface RuntimeApiEndpoint {
    baseUrl?: string;
    apiKey?: string;
}

export interface RuntimeApiConfig {
    fileUpload?: RuntimeApiEndpoint;
    agentInvitation?: RuntimeApiEndpoint;
    ol?: RuntimeApiEndpoint;
    aiEnabled?: boolean;
}

declare global {
    interface Window {
        __CRM_API_CONFIG__?: RuntimeApiConfig;
    }
}

export const getRuntimeApiConfig = (): RuntimeApiConfig =>
    (typeof window !== "undefined" && window.__CRM_API_CONFIG__) || {};

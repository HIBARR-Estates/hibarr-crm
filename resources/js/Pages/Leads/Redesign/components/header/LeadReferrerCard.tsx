import type { Lead } from "@/Types/api/leads";
import { Icon, initialsFromName } from "@/Components/Redesign";
import { useTd } from "@/Hooks/useDynamicTranslation";

interface LeadReferrerCardProps {
    lead: Lead;
}

/**
 * Read-only chip showing who referred the lead, placed beside LeadOwnerCard.
 * The referrer is write-once (set from the lead info panel), so this never
 * edits; it renders nothing while the lead has no referrer.
 */
export default function LeadReferrerCard({ lead }: LeadReferrerCardProps) {
    const { td } = useTd();

    if (!lead.referred_by_agent_id) return null;

    const name =
        lead.referred_by_agent?.user?.name ||
        `#${lead.referred_by_agent_id}`;

    return (
        <div
            className="lr-owner-card lr-referrer-card"
            style={{
                display: "inline-flex",
                alignItems: "center",
                gap: 10,
                background: "var(--dr-surface)",
                border: "1px solid var(--dr-border)",
                borderRadius: 10,
                padding: "8px 12px",
            }}
        >
            <span
                style={{
                    width: 34,
                    height: 34,
                    borderRadius: "50%",
                    background: "var(--dr-bg)",
                    border: "1px solid var(--dr-border)",
                    color: "var(--dr-text-muted)",
                    display: "flex",
                    alignItems: "center",
                    justifyContent: "center",
                    fontSize: 12,
                    fontWeight: 700,
                    flexShrink: 0,
                }}
            >
                {lead.referred_by_agent?.user?.name ? (
                    initialsFromName(name)
                ) : (
                    <Icon name="users" size={15} />
                )}
            </span>
            <span style={{ minWidth: 0 }}>
                <span
                    style={{
                        display: "block",
                        fontSize: 10,
                        fontWeight: 700,
                        letterSpacing: "0.06em",
                        textTransform: "uppercase",
                        color: "var(--dr-text-hint)",
                    }}
                >
                    {td("Referrer", { source: "en" })}
                </span>
                <span
                    style={{
                        display: "block",
                        fontSize: 13,
                        fontWeight: 600,
                        color: "var(--dr-text)",
                        overflow: "hidden",
                        textOverflow: "ellipsis",
                        whiteSpace: "nowrap",
                    }}
                >
                    {name}
                </span>
            </span>
        </div>
    );
}

import { Icon } from "@/Components/Redesign";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import useTranslation from "@/Hooks/useTranslation";
import { lifecycleToneColors } from "../../config/lifecycleBanners";
import type { LeadBannerMode } from "../../types";

interface NextBestStepBarProps {
    mode: LeadBannerMode;
    statusKey: string;
    answered?: number;
    total?: number;
    dealCount?: number;
    /** True while a qualification call is being started/resumed. */
    busy?: boolean;
    onPrimary: () => void;
    onSecondary?: () => void;
    onViewAnswers?: () => void;
}

/**
 * The one thing to do next for this lead, in the colour of its status. Replaces the old lifecycle banner when
 * the status strip is on; it follows the same banner mode, so the same handlers run.
 */
export default function NextBestStepBar({
    mode,
    statusKey,
    answered = 0,
    total = 0,
    dealCount = 0,
    busy = false,
    onPrimary,
    onSecondary,
    onViewAnswers,
}: NextBestStepBarProps) {
    const { t } = useTranslation();
    const colors = lifecycleToneColors(statusKey);
    const base = "pages.leads.status_strip";

    const content = (() => {
        switch (mode) {
            case "qualify_resume":
                return {
                    title: t(`${base}.qr_title`),
                    hint: t(`${base}.qr_hint`, { answered, total }),
                    primary: t(`${base}.resume`),
                };
            case "qualified":
                return {
                    title: t(`${base}.q_title`),
                    hint: t(`${base}.q_hint`),
                    primary: t(`${base}.create_deal`),
                    secondary: onViewAnswers
                        ? { label: t(`${base}.view_answers`), run: onViewAnswers }
                        : undefined,
                };
            case "converted":
                // Converted but no deal linked (e.g. the deal was deleted or the
                // status was set by hand): point at creating one instead.
                if (dealCount === 0) {
                    return {
                        title: t(`${base}.c_none_title`),
                        hint: t(`${base}.c_none_hint`),
                        primary: t(`${base}.create_deal`),
                    };
                }
                return {
                    title: t(`${base}.c_title`),
                    hint:
                        dealCount > 1
                            ? t(`${base}.c_hint_many`, { count: dealCount })
                            : t(`${base}.c_hint_one`),
                    primary:
                        dealCount > 1
                            ? t(`${base}.open_latest`)
                            : t(`${base}.open_deal`),
                    secondary: onSecondary
                        ? { label: t(`${base}.create_another`), run: onSecondary }
                        : undefined,
                };
            case "nurture":
                return {
                    title: t(`${base}.n_title`),
                    hint: t(`${base}.n_hint`),
                    primary: t(`${base}.start`),
                };
            case "closed":
                return {
                    title: t(`${base}.x_title`),
                    hint: t(`${base}.x_hint`),
                    primary: t(`${base}.reactivate`),
                    secondary: onViewAnswers
                        ? { label: t(`${base}.view_answers`), run: onViewAnswers }
                        : undefined,
                };
            default:
                return {
                    title: t(`${base}.qs_title`),
                    hint: t(`${base}.qs_hint`),
                    primary: t(`${base}.start`),
                };
        }
    })();

    // Dots follow the questions answered; fall back to a plain bar when the total is large.
    const showDots = mode === "qualify_resume" && total > 0 && total <= 12;

    return (
        <div
            data-tour="lead-next-best-step"
            style={{
                display: "flex",
                alignItems: "center",
                gap: 16,
                flexWrap: "wrap",
                background: colors.soft,
                border: `1px solid ${colors.mid}`,
                borderRadius: 12,
                padding: "12px 16px",
                marginTop: 10,
            }}
        >
            <div style={{ flex: 1, minWidth: 220 }}>
                <div
                    style={{
                        fontSize: 11,
                        fontWeight: 700,
                        letterSpacing: "0.08em",
                        textTransform: "uppercase",
                        color: colors.solid,
                    }}
                >
                    {t(`${base}.next_label`)}
                </div>
                <div
                    style={{
                        fontWeight: 650,
                        fontSize: 15,
                        color: T.NAVY,
                        marginTop: 2,
                    }}
                >
                    {content.title}
                </div>
                <div
                    style={{
                        fontSize: 12,
                        color: T.TEXT_MUTED,
                        marginTop: 2,
                        display: "flex",
                        alignItems: "center",
                        gap: 8,
                        flexWrap: "wrap",
                    }}
                >
                    {showDots && (
                        <span
                            aria-hidden="true"
                            style={{ display: "inline-flex", gap: 3 }}
                        >
                            {Array.from({ length: total }).map((_, index) => (
                                <span
                                    key={index}
                                    style={{
                                        width: 8,
                                        height: 8,
                                        borderRadius: "50%",
                                        background:
                                            index < answered
                                                ? colors.solid
                                                : colors.mid,
                                    }}
                                />
                            ))}
                        </span>
                    )}
                    {content.hint}
                </div>
            </div>
            <div
                style={{
                    display: "flex",
                    gap: 8,
                    alignItems: "center",
                    flexWrap: "wrap",
                }}
            >
                {content.secondary && (
                    <button
                        type="button"
                        className="v2-btn v2-btn-ghost"
                        onClick={content.secondary.run}
                    >
                        {content.secondary.label}
                    </button>
                )}
                <button
                    type="button"
                    className="v2-btn v2-btn-solid"
                    disabled={busy}
                    style={busy ? { opacity: 0.6, cursor: "not-allowed" } : undefined}
                    onClick={onPrimary}
                >
                    {busy ? t(`${base}.starting`) : content.primary}
                    {!busy && <Icon name="chevron-right" size={14} />}
                </button>
            </div>
        </div>
    );
}

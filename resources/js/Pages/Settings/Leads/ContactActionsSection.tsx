import { useEffect, useState } from "react";
import axios from "axios";
import { App } from "antd";
import Button from "@/Components/Redesign/primitives/Button";
import Icon from "@/Components/Redesign/primitives/Icon";
import {
    REDESIGN_TOKENS as T,
    REDESIGN_TYPE,
} from "@/Components/Redesign/tokens";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import {
    CONTACT_CTA_ACTION_LABELS,
    CONTACT_METHOD_LABELS,
    DEFAULT_CONTACT_CTA_ACTIONS,
    type ContactCtaAction,
    type ContactCtaActions,
} from "@/Features/Leads/ContactSla/contactCta";
import type { ContactMethod } from "@/Pages/Leads/Redesign/adapters/contactSla";

const METHODS: ContactMethod[] = ["call", "whatsapp", "email"];

/**
 * Which CRM action the button beside a lead's contact clock runs, for each recommended method. The
 * lead table shows that button (and the lead page's banner names the method); the channel decides the
 * method, this decides what pressing the button does.
 */
export default function ContactActionsSection({
    actions,
    options,
}: {
    actions: ContactCtaActions | undefined;
    options: Record<ContactMethod, ContactCtaAction[]> | undefined;
}) {
    const { t } = useTranslation();
    const { td } = useTd();
    const { message } = App.useApp();
    const [saved, setSaved] = useState<ContactCtaActions>(
        actions ?? DEFAULT_CONTACT_CTA_ACTIONS,
    );
    const [values, setValues] = useState<ContactCtaActions>(saved);
    const [saving, setSaving] = useState(false);

    // A reload sends the server's copy: start again from it.
    useEffect(() => {
        const next = actions ?? DEFAULT_CONTACT_CTA_ACTIONS;
        setSaved(next);
        setValues(next);
    }, [actions]);
    const changed = METHODS.some((method) => values[method] !== saved[method]);

    const save = async () => {
        setSaving(true);
        try {
            await axios.put(
                route("settings-leads.contact-actions.update"),
                values,
                {
                    headers: { Accept: "application/json" },
                },
            );
            message.success(td("Settings saved", { source: "en" }));
            // The saved copy now matches the form, so the dirty flag clears without a reload.
            setSaved(values);
        } catch {
            message.error(
                td("Could not save the contact actions", { source: "en" }),
            );
        } finally {
            setSaving(false);
        }
    };

    return (
        <section
            style={{
                marginTop: 28,
                paddingTop: 20,
                borderTop: `1px solid ${T.BORDER_SOFT}`,
            }}
        >
            <h3
                style={{
                    margin: "0 0 6px",
                    fontSize: REDESIGN_TYPE.BODY,
                    fontWeight: 700,
                    color: T.NAVY,
                }}
            >
                {td("Contact button on the lead table", { source: "en" })}
            </h3>
            <p
                style={{
                    margin: "0 0 14px",
                    fontSize: REDESIGN_TYPE.BODY,
                    color: T.TEXT_MUTED,
                    maxWidth: 560,
                    lineHeight: 1.45,
                }}
            >
                {td(
                    "A channel recommends how to reach a new lead. Choose what the button next to the countdown does for each method.",
                    { source: "en" },
                )}
            </p>
            <div style={{ display: "grid", gap: 12, maxWidth: 560 }}>
                {METHODS.map((method) => (
                    <div key={method} style={{ display: "grid", gap: 6 }}>
                        <label
                            htmlFor={`contact-action-${method}`}
                            style={{
                                fontSize: REDESIGN_TYPE.CAPTION,
                                fontWeight: 700,
                                letterSpacing: "0.05em",
                                textTransform: "uppercase",
                                color: T.TEXT_MUTED,
                            }}
                        >
                            {td(
                                `When the recommended method is ${CONTACT_METHOD_LABELS[method]}`,
                                { source: "en" },
                            )}
                        </label>
                        <select
                            id={`contact-action-${method}`}
                            className="dr-input"
                            value={values[method]}
                            disabled={saving}
                            onChange={(event) =>
                                setValues({
                                    ...values,
                                    [method]: event.target
                                        .value as ContactCtaAction,
                                })
                            }
                            style={{ fontSize: REDESIGN_TYPE.BODY }}
                        >
                            {(
                                options?.[method] ?? [
                                    DEFAULT_CONTACT_CTA_ACTIONS[method],
                                ]
                            ).map((action) => (
                                <option key={action} value={action}>
                                    {td(CONTACT_CTA_ACTION_LABELS[action], {
                                        source: "en",
                                    })}
                                </option>
                            ))}
                        </select>
                    </div>
                ))}
            </div>
            <p
                style={{
                    margin: "12px 0 0",
                    fontSize: REDESIGN_TYPE.CAPTION,
                    color: T.TEXT_MUTED,
                    maxWidth: 560,
                }}
            >
                {td(
                    "The clock stops at the first outbound call, email or WhatsApp message logged on the lead. Opening a WhatsApp chat does not log one by itself.",
                    { source: "en" },
                )}
            </p>
            <div
                style={{
                    display: "flex",
                    justifyContent: "flex-end",
                    marginTop: 16,
                }}
            >
                <Button
                    variant="primary"
                    icon={<Icon name="check" size={15} />}
                    onClick={save}
                    loading={saving}
                    disabled={!changed}
                >
                    {t("app.save")}
                </Button>
            </div>
        </section>
    );
}

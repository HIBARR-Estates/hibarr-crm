import Badge from "./Badge";
import useTranslation from "@/Hooks/useTranslation";

type Priority = "high" | "medium" | "low" | "highest" | "urgent";

const PRIORITY_VARIANT: Record<Priority, "red" | "amber" | "gray"> = {
    high: "red",
    medium: "amber",
    low: "gray",
    highest: "red",
    urgent: "red",
};

const DEFAULT_LABELS: Record<Priority, string> = {
    high: "High",
    medium: "Medium",
    low: "Low",
    highest: "Highest",
    urgent: "Urgent",
};

interface PriorityBadgeProps {
    priority: Priority;
    /** Override the displayed label (e.g. translated string). */
    label?: string;
}

/** Lowercase-friendly priority pill. */
/** Existing lang keys for the default labels. */
const DEFAULT_LABEL_KEYS: Record<Priority, string> = {
    high: "pages.deals.common.priority_high",
    medium: "pages.deals.common.priority_medium",
    low: "pages.deals.common.priority_low",
    highest: "pages.deals.common.priority_highest",
    urgent: "pages.deals.common.priority_urgent",
};

export default function PriorityBadge({ priority, label }: PriorityBadgeProps) {
    const { t } = useTranslation();
    const key = DEFAULT_LABEL_KEYS[priority];
    return (
        <Badge variant={PRIORITY_VARIANT[priority] ?? "amber"}>
            {label ?? (key ? t(key) : DEFAULT_LABELS[priority] ?? priority)}
        </Badge>
    );
}

import useTranslation from "@/Hooks/useTranslation";
import Segmented from "./Segmented";
import type {
    RecordScopeEntity,
    RecordScopeKey,
    RecordScopeProp,
} from "@/Hooks/useRecordScope";

interface Props {
    entity: RecordScopeEntity;
    scope: RecordScopeProp | null | undefined;
    onChange: (next: RecordScopeKey) => void;
    /** Optional tallies per pill, e.g. from a deferred count. */
    counts?: Partial<Record<RecordScopeKey, number | undefined>>;
}

/**
 * "My leads · Team leads · Acme Team · All leads" — the one scope switcher every list uses.
 * The team pill carries the team's name so it is clear why those records are visible. Renders
 * nothing when the feature is off or there is no choice to make.
 */
export default function RecordScopePills({
    entity,
    scope,
    onChange,
    counts,
}: Props) {
    const { t } = useTranslation();

    if (!scope || scope.pills.length < 2) return null;

    const labelFor = (key: RecordScopeKey): string => {
        const label = t(`pages.record_scope.${entity}.${key}`);
        return key === "team" && scope.team
            ? t("pages.record_scope.team_named", {
                  label,
                  team: scope.team.name,
              })
            : label;
    };

    return (
        <div data-tour={`${entity}-record-scope`}>
            <Segmented
                value={scope.active}
                ariaLabel={t("pages.record_scope.aria")}
                onChange={onChange}
                options={scope.pills.map((key) => ({
                    value: key,
                    label: labelFor(key),
                    count: counts?.[key],
                }))}
            />
        </div>
    );
}

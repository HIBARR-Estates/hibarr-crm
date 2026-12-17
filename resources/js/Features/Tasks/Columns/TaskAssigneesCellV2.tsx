import { useCallback, useState } from "react";
import { Task } from "@/Types/Task";
import RowPeopleEdit from "@/Components/Redesign/table/RowPeopleEdit";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import { useFormData } from "@/Hooks/useFormData";
import { useDebounce } from "@/Hooks/useDebounce";
import { usePage } from "@inertiajs/react";
import { useTd } from "@/Hooks/useDynamicTranslation";

interface EmployeeRecord {
    id: number;
    name: string;
    image_url?: string;
}

interface TaskAssigneesCellV2Props {
    task: Task;
    editable: boolean;
    onSave: (task: Task, userIds: number[]) => Promise<boolean>;
}

/**
 * Assignees (faces and short name, pencil to change) with the assigner fixed underneath. The people
 * list is only fetched once the popover has been opened, so a page of rows costs no extra requests.
 */
export default function TaskAssigneesCellV2({
    task,
    editable,
    onSave,
}: TaskAssigneesCellV2Props) {
    const { td } = useTd();
    const currentUserId = (usePage().props as any).auth?.user?.id as
        | number
        | undefined;
    const [opened, setOpened] = useState(false);
    const [query, setQuery] = useState("");
    const debounced = useDebounce(query, 300);
    const { data, loading } = useFormData<EmployeeRecord>("employees", {
        search: debounced,
        per_page: 20,
        paginate: false,
        enabled: opened,
    });
    const options = ((data as EmployeeRecord[] | undefined) ?? []).map(
        (employee) => ({
            id: employee.id,
            name: employee.name,
            image: employee.image_url,
        }),
    );
    const assigner = task.assigner ?? task.created_by;
    const label = (text: string) => td(text, { source: "en" });
    const handleOpen = useCallback(() => setOpened(true), []);

    return (
        <RowPeopleEdit
            toastKey={`task-assignees-${task.id}`}
            currentUserId={currentUserId}
            people={(task.users ?? []).map((user) => ({
                id: user.id,
                name: user.name,
                image: (user as { image_url?: string }).image_url ?? user.image,
            }))}
            editable={editable}
            options={options}
            loading={loading}
            onQueryChange={setQuery}
            onOpen={handleOpen}
            onSave={(ids) => onSave(task, ids)}
            labels={{
                edit: label("Change assignees"),
                none: "—",
                search: label("Search people"),
                loading: label("Loading…"),
                empty: label("No people found"),
                cancel: label("Cancel"),
                done: label("Done"),
                updated: label("Assignees updated"),
                undo: label("Undo"),
                you: label("You"),
            }}
            below={
                assigner && (
                    <span
                        className="block truncate"
                        style={{ fontSize: 12, color: T.TEXT_MUTED }}
                    >
                        {label("by")}{" "}
                        {currentUserId != null && assigner.id === currentUserId
                            ? label("You")
                            : assigner.name}
                    </span>
                )
            }
        />
    );
}

import { useEffect, type KeyboardEvent, type RefObject } from "react";

const ITEMS = "button:not([disabled]), a[href]";

/**
 * Keyboard use of a menu that is portaled to document.body, and so sits outside the tab order of its trigger
 * and of any modal around it. Focus moves to the chosen (else the first) item on open and back to the trigger
 * on close. Put the returned handler on the menu: arrows, Home and End move between items, Tab closes.
 */
export default function useFloatingMenuFocus(
    /** True once the menu is in the DOM. */
    shown: boolean,
    triggerRef: RefObject<HTMLElement | null>,
    menuRef: RefObject<HTMLElement | null>,
    onClose: () => void,
    /** False when something else in the menu, such as a search box, takes the focus. */
    focusItem = true,
) {
    useEffect(() => {
        const menu = menuRef.current;
        const trigger = triggerRef.current;
        if (!shown || !menu) return undefined;
        if (focusItem) {
            const item =
                menu.querySelector<HTMLElement>('[aria-checked="true"]:not([disabled])') ??
                menu.querySelector<HTMLElement>(ITEMS);
            item?.focus();
        }
        return () => {
            // Leave the focus alone when it has already moved on, e.g. to a clicked field.
            const active = document.activeElement;
            if (!active || active === document.body || menu.contains(active)) {
                trigger?.focus({ preventScroll: true });
            }
        };
    }, [shown, focusItem, menuRef, triggerRef]);

    return (event: KeyboardEvent) => {
        if (!["ArrowDown", "ArrowUp", "Home", "End", "Tab"].includes(event.key)) return;
        event.preventDefault();
        event.stopPropagation();
        if (event.key === "Tab") {
            onClose();
            return;
        }
        const items = Array.from(menuRef.current?.querySelectorAll<HTMLElement>(ITEMS) ?? []);
        if (items.length === 0) return;
        const index = items.indexOf(document.activeElement as HTMLElement);
        const next = {
            ArrowDown: index + 1,
            ArrowUp: index < 0 ? items.length - 1 : index - 1,
            Home: 0,
            End: items.length - 1,
        }[event.key] as number;
        items[(next + items.length) % items.length].focus();
    };
}

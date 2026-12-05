import { useSyncExternalStore } from "react";

/**
 * One clock for the whole table: every countdown cell reads the same once-a-second tick instead of
 * running an interval of its own (a page of 100 leads would otherwise run 100). The interval runs
 * only while at least one cell is mounted.
 */
let tick = Date.now();
const listeners = new Set<() => void>();
let timer: number | undefined;

function subscribe(listener: () => void): () => void {
    listeners.add(listener);
    if (listeners.size === 1) {
        tick = Date.now();
        timer = window.setInterval(() => {
            tick = Date.now();
            listeners.forEach((fn) => fn());
        }, 1000);
    }
    return () => {
        listeners.delete(listener);
        if (listeners.size === 0 && timer !== undefined) {
            window.clearInterval(timer);
            timer = undefined;
        }
    };
}

/** The browser's time, in ms, refreshed every second while the component is mounted. */
export default function useSharedNow(): number {
    return useSyncExternalStore(
        subscribe,
        () => tick,
        () => tick,
    );
}

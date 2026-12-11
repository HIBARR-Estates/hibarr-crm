import { useCallback, useEffect, useState } from "react";
import axios from "axios";
import type {
    SoftphoneAudioConfigsPayload,
    SoftphoneAudioConfigsResponse,
    SoftphoneAudioOverrides,
} from "@/Types/api/softphone";

/** "all" targets every line; a number targets that line. */
export type AudioConfigScope = "all" | number;

/**
 * Admin CRUD for the call audio overrides. The server answers every write with
 * the fresh payload, which replaces the local state: no reload, no refetch.
 */
export default function useSoftphoneAudioConfigs() {
    const [payload, setPayload] = useState<SoftphoneAudioConfigsPayload | null>(null);
    const [loading, setLoading] = useState(true);
    const [failed, setFailed] = useState(false);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        let cancelled = false;
        axios
            .get<SoftphoneAudioConfigsResponse>(route("telephony.softphone.audio-configs.index"))
            .then((response) => !cancelled && setPayload(response.data.data))
            .catch(() => !cancelled && setFailed(true))
            .finally(() => !cancelled && setLoading(false));
        return () => {
            cancelled = true;
        };
    }, []);

    /** Run a write, keep the payload it returns; rethrows so the caller can report. */
    const write = useCallback(async (request: () => Promise<{ data: SoftphoneAudioConfigsResponse }>) => {
        setSaving(true);
        try {
            const response = await request();
            setPayload(response.data.data);
        } finally {
            setSaving(false);
        }
    }, []);

    const save = useCallback(
        (scope: AudioConfigScope, settings: SoftphoneAudioOverrides) =>
            write(() =>
                axios.put(route("telephony.softphone.audio-configs.upsert", scope), { settings }),
            ),
        [write],
    );

    const resetLine = useCallback(
        (lineId: number) =>
            write(() => axios.delete(route("telephony.softphone.audio-configs.destroy", lineId))),
        [write],
    );

    return { payload, loading, failed, saving, save, resetLine };
}

import { usePage } from "@inertiajs/react";
import useClickToCall from "@/Hooks/useClickToCall";
import useSoftphone, { canPlaceCrmCall } from "@/Hooks/useSoftphone";

/**
 * Whether this user can place a call from the CRM (softphone line or click-to-call bridge). Called
 * once by the page and passed to every row, so a table does not subscribe to the softphone per row.
 */
export default function useCanPlaceCall(): boolean {
    const { props } = usePage();
    const { isEnabled: olEnabled } = useClickToCall();
    const { isEnabled: softphoneFeatureEnabled, devices } = useSoftphone();
    return canPlaceCrmCall({
        softphoneEnabled:
            softphoneFeatureEnabled &&
            props.featureFlags?.["crm.softphone"] === true,
        user: props.auth?.user,
        permissions: props.auth?.permissions,
        deviceCount: devices.length,
        clickToCallEnabled: olEnabled,
    });
}

import { useState, useCallback, useEffect, useMemo, useRef } from "react";
import { router, usePage } from "@inertiajs/react";
import DashboardLayout from "../../Components/DashboardLayout";
import PageLayout from "../../Components/PageLayout";
import useTranslation from "@/Hooks/useTranslation";
import { identityTd, type TdFn } from "@/lib/dynamicTranslation";
import {
    Button,
    App,
    Drawer,
    Form,
    Input,
    Select,
    Dropdown,
    Popconfirm,
    Card,
    Space,
    InputNumber,
    Upload,
    Tooltip,
    Empty,
    Divider,
    Progress,
    Typography,
    Image,
    Avatar,
    Badge,
    Tabs,
    Alert,
} from "antd";
import { DataTable } from "@/Components/DataTable";
import type { LaravelPaginationMeta } from "@/Components/DataTable";
import type {
    MenuProps,
    TableColumnsType,
    UploadFile,
    UploadProps,
} from "antd";
import type { PageProps } from "../../Components/DashboardLayout";
import {
    PlusOutlined,
    EditOutlined,
    DeleteOutlined,
    MoreOutlined,
    EnvironmentOutlined,
    UploadOutlined,
    CloseOutlined,
    CarOutlined,
    RocketOutlined,
    CameraOutlined,
    InfoCircleOutlined,
    CheckCircleOutlined,
    PictureOutlined,
    ThunderboltOutlined,
} from "@ant-design/icons";
import type {
    ProjectLocation,
    CreateProjectLocationInput,
    LocationAirport,
    LocationInfrastructure,
} from "../../Types/developerProject";
import { useApiMutate } from "@/lib/api/client/useApiMutate";
import { ApiSuccessResponse } from "@/lib/api/types";
import {
    useLocationFormUpload,
    LocationFormValues,
} from "@/Hooks/useLocationFormUpload";
import { useGenerateDescription } from "@/lib/ai";
import { useApiQuery } from "@/lib/api/client/useApiQuery";
import type { CityLookupValue, PropertyEnumValues } from "@/Types";
import HtmlEditor from "@/Components/HtmlEditor";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { formatLocationNameForDisplay } from "@/lib/utils";
import { PROJECT_LOCATION_COLUMNS_V2 } from "@/Features/ProjectLocations/Columns/v2";
import dayjs from "dayjs";
import { formatCompanyDate, formatCompanyDateTime } from "@/lib/companyDateTime";

const { Text, Title } = Typography;

interface LocationAirportOption {
    id: number;
    name: string;
    code?: string | null;
    label?: string | null;
    image_url?: string | null;
}

interface LocationAirportsResponse {
    status: string;
    airports: LocationAirportOption[];
}

interface LocationInfrastructureOption {
    id: number;
    name: string;
    icon?: string | null;
    label?: string | null;
    image_url?: string | null;
}

interface LocationInfrastructuresResponse {
    status: string;
    infrastructures: LocationInfrastructureOption[];
}

interface LocationSummary {
    id: number;
    name: string;
    full_address?: string | null;
    state?: string | null;
}

interface LocationsListResponse {
    status: string;
    locations: LocationSummary[];
}

interface LocationDetailResponse {
    status: string;
    location: ProjectLocation;
}

const humanizeConfigName = (value: string) =>
    value
        .replace(/_/g, " ")
        .replace(/\b\w/g, (char) => char.toUpperCase());

const toNumericId = (value: unknown): number | undefined => {
    if (value === null || value === undefined || value === "") {
        return undefined;
    }

    const parsed = Number(value);
    return Number.isFinite(parsed) ? parsed : undefined;
};

const formatAirportLabel = (airport: LocationAirportOption) => {
    const base = airport.label || humanizeConfigName(airport.name);
    return airport.code ? `${base} (${airport.code})` : base;
};

const formatInfrastructureLabel = (item: LocationInfrastructureOption) =>
    item.label || humanizeConfigName(item.name);

const buildAirportFormRows = (
    configAirports: LocationAirportOption[],
    saved?: LocationAirport[] | null,
) => {
    const savedById = new Map<number, LocationAirport>();

    (saved || []).forEach((airport) => {
        const id = toNumericId(airport.airport_id);
        if (id !== undefined && !savedById.has(id)) {
            savedById.set(id, airport);
        }
    });

    return configAirports.map((airport) => {
        const existing = savedById.get(airport.id);

        return {
            airport_id: airport.id,
            travelTimeInMin: existing?.travelTimeInMin,
        };
    });
};

const getLocationCity = (location: ProjectLocation) =>
    location.address?.city ?? location.city;

const getLocationArea = (location: ProjectLocation) =>
    location.address?.state ?? location.area;

const resolveLookupName = (
    stored: string | undefined,
    options: Array<{ name: string; label: string }>,
): string | undefined => {
    if (!stored) {
        return undefined;
    }

    if (options.some((option) => option.name === stored)) {
        return stored;
    }

    const byLabel = options.find((option) => option.label === stored);
    return byLabel?.name ?? stored;
};

const resolveAreaName = (
    stored: string | undefined,
    cityName: string | undefined,
    enumValues: PropertyEnumValues,
): string | undefined => {
    if (!stored) {
        return undefined;
    }

    const cityAreas =
        (cityName && enumValues.areas_by_city?.[cityName]) || [];
    const resolvedInCity = resolveLookupName(stored, cityAreas);
    if (resolvedInCity && cityAreas.some((area) => area.name === resolvedInCity)) {
        return resolvedInCity;
    }

    return resolveLookupName(stored, enumValues.areas || []);
};

const getMeaningfulText = (value?: string | null) => {
    if (!value) {
        return "";
    }

    return value
        .replace(/<[^>]*>/g, " ")
        .replace(/&nbsp;/gi, " ")
        .trim();
};

const truncateText = (value: string, maxLength: number) =>
    value.length > maxLength
        ? `${value.slice(0, maxLength).trimEnd()}…`
        : value;

// ============================================
// Types
// ============================================

interface PaginationData {
    data: ProjectLocation[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

export interface IndexProps extends PageProps {
    pageTitle: string;
    locations: PaginationData;
    filters: {
        search?: string;
    };
}

// ============================================
// Image Upload Component
// ============================================

interface ImageUploaderProps {
    value?: UploadFile[];
    onChange?: (fileList: UploadFile[]) => void;
    existingUrl?: string;
    placeholder?: string;
    maxCount?: number;
}

const ImageUploader: React.FC<ImageUploaderProps> = ({
    value = [],
    onChange,
    existingUrl,
    placeholder = "Upload Image",
    maxCount = 1,
}) => {
    const { td } = useTd();
    const handleChange: UploadProps["onChange"] = ({ fileList }) => {
        onChange?.(fileList);
    };

    const uploadButton = (
        <div className="flex flex-col items-center justify-center p-4 border-2 border-dashed border-gray-300 rounded-lg hover:border-blue-400 transition-colors cursor-pointer bg-gray-50 hover:bg-blue-50">
            <UploadOutlined className="text-2xl text-gray-400 mb-2" />
            <span className="text-sm text-gray-500">{placeholder}</span>
        </div>
    );

    // Show existing image if no new file selected
    if (existingUrl && value.length === 0) {
        return (
            <div className="relative group">
                <Image
                    src={existingUrl}
                    alt={td("Current image", { source: "en" })}
                    className="rounded-lg object-cover"
                    width={120}
                    height={80}
                    fallback="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAMIAAADDCAYAAADQvc6UAAABRWlDQ1BJQ0MgUHJvZmlsZQAAKJFjYGASSSwoyGFhYGDIzSspCnJ3UoiIjFJgf8LAwSDCIMogwMCcmFxc4BgQ4ANUwgCjUcG3awyMIPqyLsis7PPOq3QdDFcvjV3jOD1boQVTPQrgSkktTgbSf4A4LbmgqISBgTEFyFYuLykAsTuAbJEioKOA7DkgdjqEvQHEToKwj4DVhAQ5A9k3gGyB5IxEoBmML4BsnSQk8XQkNtReEOBxcfXxUQg1Mjc0dyHgXNJBSWpFCYh2zi+oLMpMzyhRcASGUqqCZ16yno6CkYGRAQMDKMwhqj/fAIcloxgHQqxAjIHBEugw5sUIsSQpBobtQPdLciLEVJYzMPBHMDBsayhILEqEO4DxG0txmrERhM29nYGBddr//5/DGRjYNRkY/l7////39v///y4Dmn+LgeHANwDrkl1AuO+pmgAAADhlWElmTU0AKgAAAAgAAYdpAAQAAAABAAAAGgAAAAAAAqACAAQAAAABAAAAwqADAAQAAAABAAAAwwAAAAD9b/HnAAAHlklEQVR4Ae3dP3PTWBSGcbGzM6GCKqlIBRV0dHRJFarQ0eUT8LH4BnRU0NHR0UEFVdIlFRV7TzRksomPY8uykTk/zewQfKw/9teleIf0wNIWVAuZEACh..."
                />
                <Upload
                    accept="image/*"
                    showUploadList={false}
                    beforeUpload={() => false}
                    onChange={handleChange}
                    maxCount={maxCount}
                    className="absolute inset-0 opacity-0 group-hover:opacity-100 transition-opacity"
                >
                    <div className="absolute inset-0 bg-black bg-opacity-50 rounded-lg flex items-center justify-center">
                        <CameraOutlined className="text-white text-xl" />
                    </div>
                </Upload>
            </div>
        );
    }

    return (
        <Upload
            accept="image/*"
            listType="picture-card"
            fileList={value}
            onChange={handleChange}
            beforeUpload={() => false}
            maxCount={maxCount}
            className="location-uploader"
        >
            {value.length < maxCount && uploadButton}
        </Upload>
    );
};

// ============================================
// Form Drawer Component
// ============================================

// Maps a Form.List/Form.Item's root field name (first segment of an
// errorFields[i].name path from Ant's validation error) to the Tabs key
// that field lives under, for cross-tab validation-error indicators.
const FIELD_TO_TAB: Record<string, string> = {
    name: "basic",
    description: "basic",
    address_city: "basic",
    address_state: "basic",
    address_street: "basic",
    address_country: "basic",
    address_postalCode: "basic",
    location_image: "basic",
    map_image: "basic",
    attractions: "attractions",
    infrastructure: "infrastructure",
    airports: "airports",
};

interface LocationFormDrawerProps {
    open: boolean;
    onClose: () => void;
    location?: ProjectLocation | null;
    onSuccess: () => void;
    td?: TdFn;
}

const LocationFormDrawer: React.FC<LocationFormDrawerProps> = ({
    open,
    onClose,
    location,
    onSuccess,
    td = identityTd,
}) => {
    const [form] = Form.useForm<LocationFormValues>();
    const { modal } = App.useApp();
    const [activeTab, setActiveTab] = useState("basic");
    const [tabErrors, setTabErrors] = useState<Set<string>>(new Set());
    const isEditing = !!location;
    const selectedCity = Form.useWatch("address_city", form);
    const selectedArea = Form.useWatch("address_state", form);
    const previousCityRef = useRef<string | undefined>(undefined);
    const populatedEditListsRef = useRef<number | null>(null);
    const populatedCopyAttractionsRef = useRef<number | undefined>(undefined);
    const populatedCopyListsRef = useRef<number | undefined>(undefined);
    const populatedAirportRowsKeyRef = useRef<string | null>(null);
    const [copySourceId, setCopySourceId] = useState<number | undefined>(
        undefined,
    );

    const { data: enumValues } = useApiQuery<PropertyEnumValues>({
        path: route("properties.enum_values"),
        options: { enabled: open },
    });

    const { data: copyFromListData } = useApiQuery<LocationsListResponse>({
        path: route("project-locations.all"),
        options: { enabled: open && !isEditing },
    });

    const { data: copySourceData } = useApiQuery<LocationDetailResponse>({
        path: copySourceId
            ? route("project-locations.show", copySourceId)
            : "",
        options: { enabled: open && !isEditing && !!copySourceId },
    });

    const copyFromOptions = useMemo(
        () =>
            (copyFromListData?.locations || []).map((loc) => ({
                value: loc.id,
                label: [loc.name, loc.full_address]
                    .filter(Boolean)
                    .join(" — "),
            })),
        [copyFromListData?.locations],
    );

    const { data: airportData } = useApiQuery<LocationAirportsResponse>({
        path: route("project-locations.airports"),
        options: { enabled: open },
    });

    const { data: infrastructureData } =
        useApiQuery<LocationInfrastructuresResponse>({
            path: route("project-locations.infrastructures"),
            options: { enabled: open },
        });

    const cityOptions = useMemo(() => {
        const cities = enumValues?.cities || [];
        return cities.map((c) => ({
            value: c.name,
            label: c.label,
            description: c.description,
        }));
    }, [enumValues?.cities]);

    const configuredAirports = airportData?.airports || [];

    const infrastructureOptions = useMemo(() => {
        const options = (infrastructureData?.infrastructures || []).map(
            (item) => ({
                value: item.id,
                label: formatInfrastructureLabel(item),
            }),
        );
        const knownIds = new Set(options.map((option) => option.value));

        location?.infrastructure?.forEach((item) => {
            const id = toNumericId(item.infrastructure_id);
            if (id !== undefined && !knownIds.has(id)) {
                options.push({
                    value: id,
                    label: item.name || `Infrastructure #${id}`,
                });
                knownIds.add(id);
            }
        });

        return options;
    }, [infrastructureData?.infrastructures, location?.infrastructure]);

    const infrastructureById = useMemo(
        () =>
            Object.fromEntries(
                (infrastructureData?.infrastructures || []).map((item) => [
                    item.id,
                    item,
                ]),
            ),
        [infrastructureData?.infrastructures],
    );

    const areaOptions = useMemo(() => {
        if (!selectedCity || !enumValues?.areas_by_city) {
            return [];
        }

        const areas = enumValues.areas_by_city[selectedCity] || [];
        const options = areas.map((a) => ({
            value: a.name,
            label: a.label,
        }));
        const knownValues = new Set(options.map((option) => option.value));

        if (location && selectedCity) {
            const storedArea = getLocationArea(location);
            const resolvedArea = resolveAreaName(
                storedArea,
                selectedCity,
                enumValues,
            );

            if (
                resolvedArea &&
                !knownValues.has(resolvedArea) &&
                storedArea
            ) {
                const matchedArea = areas.find(
                    (area) => area.name === resolvedArea,
                );
                options.push({
                    value: resolvedArea,
                    label: matchedArea?.label || storedArea,
                });
            }
        }

        return options;
    }, [selectedCity, enumValues, location]);

    const selectedCityDescription = useMemo(() => {
        const selected = cityOptions.find(
            (city) => city.value === selectedCity,
        );
        if (typeof selected?.description !== "string") {
            return "";
        }
        return selected.description;
    }, [cityOptions, selectedCity]);

    const autoLocationName = useMemo(() => {
        const cityLabel =
            cityOptions.find((city) => city.value === selectedCity)?.label ||
            "";
        const areaLabel =
            areaOptions.find((area) => area.value === selectedArea)?.label ||
            "";

        return [areaLabel, cityLabel].filter(Boolean).join(", ");
    }, [areaOptions, cityOptions, selectedArea, selectedCity]);

    const locationDescriptionValidator = useCallback(
        (formData: Record<string, any>) => {
            const missing: string[] = [];
            const name = String(formData.name ?? "").trim();
            const descriptionText = getMeaningfulText(formData.description);
            const hasContext =
                descriptionText !== "" ||
                String(formData.address_street ?? "").trim() !== "" ||
                String(formData.address_city ?? "").trim() !== "" ||
                String(formData.address_state ?? "").trim() !== "" ||
                String(formData.address_country ?? "").trim() !== "" ||
                (formData.attractions?.length || 0) > 0 ||
                (formData.infrastructure?.length || 0) > 0 ||
                (formData.airports?.length || 0) > 0;

            if (!name) {
                missing.push("Location Name");
            }

            if (!hasContext) {
                missing.push("Description or address details");
            }

            return { sufficient: missing.length === 0, missing };
        },
        [],
    );

    const {
        isEnabled: aiEnabled,
        isGenerating: isGeneratingDescription,
        error: descriptionError,
        insufficientMessage,
        generate: generateDescription,
    } = useGenerateDescription({
        endpoint: route("properties.ai-description"),
        featureContext: "location_description",
        validateFormData: locationDescriptionValidator,
    });

    // File upload hook
    const { isUploading, uploadProgress, processAndSubmit } =
        useLocationFormUpload();

    // Source of truth for "already uploaded" URLs to fall back to:
    // the location being edited, or (on create) the location being copied from.
    const referenceLocation = location ?? copySourceData?.location;

    // API mutations
    const createMutation = useApiMutate<
        CreateProjectLocationInput,
        ProjectLocation,
        ApiSuccessResponse<ProjectLocation>
    >(route("project-locations.store"), "POST", () => {
        form.resetFields();
        onClose();
        onSuccess();
    });

    const updateMutation = useApiMutate<
        CreateProjectLocationInput,
        ProjectLocation,
        ApiSuccessResponse<ProjectLocation>
    >(
        location ? route("project-locations.update", location.id) : "",
        "PUT",
        () => {
            form.resetFields();
            onClose();
            onSuccess();
        },
    );

    const isLoading =
        isUploading || createMutation.isPending || updateMutation.isPending;

    const handleSubmit = async () => {
        setTabErrors(new Set());

        try {
            const values = await form.validateFields();

            // Process files and transform to API payload
            const payload = await processAndSubmit(values, referenceLocation);

            // Submit via API
            if (isEditing && location) {
                updateMutation.mutate(payload);
            } else {
                createMutation.mutate(payload);
            }
        } catch (error) {
            const errorFields = (
                error as { errorFields?: { name: (string | number)[] }[] }
            )?.errorFields;

            if (!errorFields?.length) {
                console.error("Validation failed:", error);
                return;
            }

            const failedTabs = new Set(
                errorFields
                    .map((field) => FIELD_TO_TAB[String(field.name[0])])
                    .filter((tab): tab is string => Boolean(tab)),
            );
            setTabErrors(failedTabs);

            if (failedTabs.size > 0 && !failedTabs.has(activeTab)) {
                const tabOrder = [
                    "basic",
                    "attractions",
                    "infrastructure",
                    "airports",
                ];
                const firstFailedTab = tabOrder.find((tab) =>
                    failedTabs.has(tab),
                );
                if (firstFailedTab) {
                    setActiveTab(firstFailedTab);
                }
            }
        }
    };

    const handleGenerateDescription = useCallback(async () => {
        const values = form.getFieldsValue(true);
        const existingDescription = values.description;

        const doGenerate = async () => {
            const description = await generateDescription(values);
            if (description) {
                form.setFieldValue("description", description);
            }
        };

        if (existingDescription?.trim()) {
            modal.confirm({
                title: td("Replace existing description?", { source: "en" }),
                content:
                    "This will replace the current location description with an AI-generated version.",
                okText: "Replace",
                cancelText: "Cancel",
                onOk: doGenerate,
            });
        } else {
            await doGenerate();
        }
    }, [form, generateDescription, modal]);

    const resolveInfrastructureId = useCallback(
        (item: LocationInfrastructure) => {
            const infrastructures = infrastructureData?.infrastructures || [];
            const numericId = toNumericId(item.infrastructure_id);

            if (
                numericId !== undefined &&
                infrastructures.some((entry) => entry.id === numericId)
            ) {
                return numericId;
            }

            if (item.name) {
                const match = infrastructures.find(
                    (entry) =>
                        entry.name === item.name ||
                        formatInfrastructureLabel(entry) === item.name,
                );
                if (match) {
                    return match.id;
                }
            }

            return numericId;
        },
        [infrastructureData?.infrastructures],
    );

    // Reset form when drawer opens/closes or location changes
    useEffect(() => {
        setTabErrors(new Set());

        if (!open) {
            populatedEditListsRef.current = null;
            populatedCopyAttractionsRef.current = undefined;
            populatedCopyListsRef.current = undefined;
            populatedAirportRowsKeyRef.current = null;
            return;
        }

        if (!location) {
            previousCityRef.current = undefined;
            populatedEditListsRef.current = null;
            populatedCopyAttractionsRef.current = undefined;
            populatedCopyListsRef.current = undefined;
            populatedAirportRowsKeyRef.current = null;
            form.resetFields();
            form.setFieldValue("airports", []);
            form.setFieldValue("infrastructure", []);
            setActiveTab("basic");
            setCopySourceId(undefined);
            return;
        }

        previousCityRef.current = undefined;

        form.setFieldsValue({
            name: location.name,
            description: location.description || undefined,
            address_street: location.address?.street,
            address_country: location.address?.country,
            address_postalCode: location.address?.postalCode,
            attractions:
                location.attractions?.map((a) => ({
                    name: a.name,
                    content: Array.isArray(a.content)
                        ? a.content.length === 1
                            ? a.content[0]
                            : a.content.join("")
                        : typeof a.content === "string"
                          ? a.content
                          : "",
                })) || [],
        });
        setActiveTab("basic");
    }, [open, location, form]);

    // Populate city/area after enum values load so Select options are available
    useEffect(() => {
        if (!open || !location || !enumValues?.cities) {
            return;
        }

        const cities = enumValues.cities as CityLookupValue[];
        const resolvedCity = resolveLookupName(getLocationCity(location), cities);
        const resolvedArea = resolveAreaName(
            getLocationArea(location),
            resolvedCity,
            enumValues,
        );

        form.setFieldsValue({
            address_city: resolvedCity,
            address_state: resolvedArea,
        });
    }, [open, location, form, enumValues]);

    // Populate infrastructure selects after lookup options are loaded.
    // Guarded by a ref so a query refetch (e.g. window refocus changing
    // infrastructureData identity) doesn't clobber user edits —
    // this only runs once per distinct location id.
    useEffect(() => {
        if (!open || !location) {
            return;
        }

        if (!infrastructureData?.infrastructures) {
            return;
        }

        if (populatedEditListsRef.current === location.id) {
            return;
        }

        form.setFieldsValue({
            infrastructure:
                location.infrastructure?.map((item) => ({
                    infrastructure_id: resolveInfrastructureId(item),
                    travelTimeInMin: item.travelTimeInMin,
                })) || [],
        });
        populatedEditListsRef.current = location.id;
    }, [
        open,
        location,
        form,
        infrastructureData?.infrastructures,
        resolveInfrastructureId,
    ]);

    // Always show configured airports as rows. Merge saved travel times by
    // airport_id so existing location data is preserved without a dropdown.
    useEffect(() => {
        if (!open) {
            return;
        }

        const configAirports = airportData?.airports;
        if (!configAirports) {
            return;
        }

        const rowsKey = location
            ? `edit-${location.id}`
            : `create-${copySourceId ?? "new"}`;

        if (populatedAirportRowsKeyRef.current === rowsKey) {
            return;
        }

        if (!location && copySourceId && copySourceData?.location?.id !== copySourceId) {
            return;
        }

        const savedAirports = location
            ? location.airports
            : copySourceData?.location?.airports;

        form.setFieldsValue({
            airports: buildAirportFormRows(configAirports, savedAirports),
        });
        populatedAirportRowsKeyRef.current = rowsKey;
    }, [
        open,
        location,
        form,
        airportData?.airports,
        copySourceId,
        copySourceData?.location,
    ]);

    // "Copy from" — prefill the create form from a selected source location.
    // Name and city/area are intentionally left out here: name is left blank
    // for the user to fill in, and city/area must be picked fresh. Photo URLs
    // carry through the submit payload via the `referenceLocation` fallback
    // and preview via the ImageUploader `existingUrl` props above.
    // Guarded by a ref keyed on copySourceId so a copySourceData refetch
    // (e.g. window refocus) doesn't wipe attractions the user already edited.
    useEffect(() => {
        if (!open || isEditing) {
            return;
        }

        const source = copySourceData?.location;
        if (!source) {
            return;
        }

        if (populatedCopyAttractionsRef.current === copySourceId) {
            return;
        }

        form.setFieldsValue({
            description: source.description || undefined,
            address_street: source.address?.street,
            address_country: source.address?.country,
            address_postalCode: source.address?.postalCode,
            attractions:
                source.attractions?.map((a) => ({
                    name: a.name,
                    content: Array.isArray(a.content)
                        ? a.content.length === 1
                            ? a.content[0]
                            : a.content.join("")
                        : typeof a.content === "string"
                          ? a.content
                          : "",
                })) || [],
        });
        populatedCopyAttractionsRef.current = copySourceId;
    }, [open, isEditing, copySourceData, copySourceId, form]);

    // Guarded by a ref keyed on copySourceId — see the attractions copy
    // effect above for why (refetch-triggered clobbering of user edits).
    useEffect(() => {
        if (!open || isEditing) {
            return;
        }

        const source = copySourceData?.location;
        if (!source) {
            return;
        }

        if (!infrastructureData?.infrastructures) {
            return;
        }

        if (populatedCopyListsRef.current === copySourceId) {
            return;
        }

        form.setFieldsValue({
            infrastructure:
                source.infrastructure?.map((item) => ({
                    infrastructure_id: resolveInfrastructureId(item),
                    travelTimeInMin: item.travelTimeInMin,
                })) || [],
        });
        populatedCopyListsRef.current = copySourceId;
    }, [
        open,
        isEditing,
        copySourceData,
        copySourceId,
        infrastructureData?.infrastructures,
        resolveInfrastructureId,
    ]);

    useEffect(() => {
        if (!open) {
            previousCityRef.current = undefined;
            return;
        }

        if (selectedCity === undefined) {
            return;
        }

        if (previousCityRef.current === undefined) {
            previousCityRef.current = selectedCity;
            return;
        }

        if (previousCityRef.current !== selectedCity) {
            form.setFieldValue("address_state", undefined);
            previousCityRef.current = selectedCity;
        }
    }, [selectedCity, form, open]);

    // Name is a hidden, fully computed field (not user-editable) — always
    // kept in sync with the current city/area selection.
    useEffect(() => {
        if (!open) {
            return;
        }

        form.setFieldValue("name", autoLocationName || undefined);
    }, [autoLocationName, form, open]);

    useEffect(() => {
        if (!open || !selectedCityDescription) {
            return;
        }

        if (form.isFieldTouched("description")) {
            return;
        }

        const currentDescription = form.getFieldValue("description");
        if (getMeaningfulText(currentDescription)) {
            return;
        }

        form.setFieldValue("description", selectedCityDescription);
    }, [form, open, selectedCityDescription]);

    const tabItems = [
        {
            key: "basic",
            label: (
                <Badge dot={tabErrors.has("basic")} offset={[4, 2]}>
                    <span className="flex items-center gap-2">
                        <InfoCircleOutlined />
                        {td("Basic Info", { source: "en" })}
                    </span>
                </Badge>
            ),
            children: (
                <div className="flex flex-col gap-y-4">
                    {!isEditing && (
                        <Form.Item label={td("Copy From Existing Location", { source: "en" })}>
                            <Select
                                allowClear
                                showSearch
                                placeholder={td("Search a location to copy details from", { source: "en" })}
                                optionFilterProp="label"
                                options={copyFromOptions}
                                value={copySourceId}
                                onChange={(value) => {
                                    setCopySourceId(value);
                                    populatedCopyAttractionsRef.current =
                                        undefined;
                                    populatedCopyListsRef.current = undefined;
                                    populatedAirportRowsKeyRef.current = null;
                                }}
                            />
                            {copySourceId && (
                                <div className="text-xs text-gray-500 mt-1">
                                    {td("Details are copied except city, area, and name — edit anything before saving.", { source: "en" })}
                                </div>
                            )}
                        </Form.Item>
                    )}

                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <Form.Item
                            name="address_city"
                            label={td("City", { source: "en" })}
                            rules={[
                                {
                                    required: true,
                                    message: td("Please select a city", { source: "en" }),
                                },
                            ]}
                        >
                            <Select
                                options={cityOptions}
                                placeholder={td("Select city", { source: "en" })}
                                showSearch
                                optionFilterProp="label"
                            />
                        </Form.Item>

                        <Form.Item
                            name="address_state"
                            label={td("Area / District", { source: "en" })}
                        >
                            <Select
                                options={areaOptions}
                                placeholder={
                                    selectedCity
                                        ? "Select area/district"
                                        : location?.area || "Select city first"
                                }
                                showSearch
                                optionFilterProp="label"
                                disabled={!selectedCity}
                            />
                        </Form.Item>
                    </div>

                    <Form.Item
                        name="name"
                        hidden
                        rules={[
                            {
                                required: true,
                                message: td("Please select a city so the location name can be generated", { source: "en" }),
                            },
                        ]}
                    >
                        <Input />
                    </Form.Item>

                    <div className="flex items-center justify-between gap-3">
                        <label className="ant-form-item-label">
                            <span>{td("Description", { source: "en" })}</span>
                        </label>
                        {aiEnabled && (
                            <Button
                                size="small"
                                icon={<ThunderboltOutlined />}
                                onClick={handleGenerateDescription}
                                loading={isGeneratingDescription}
                            >
                                {isGeneratingDescription
                                    ? "Generating..."
                                    : "Generate with AI"}
                            </Button>
                        )}
                    </div>
                    <Form.Item name="description" noStyle>
                        <HtmlEditor
                            placeholder={td("Describe this location and its key features...", { source: "en" })}
                            disabled={isGeneratingDescription}
                            height={220}
                        />
                    </Form.Item>
                    {insufficientMessage && (
                        <Alert
                            message={insufficientMessage}
                            type="info"
                            showIcon
                            closable
                        />
                    )}
                    {descriptionError && (
                        <Alert
                            message={descriptionError}
                            type="error"
                            showIcon
                            closable
                        />
                    )}

                    <Divider orientation="left" plain>
                        <Text type="secondary">
                            <EnvironmentOutlined className="mr-2" />
                            {td("Address Details", { source: "en" })}
                        </Text>
                    </Divider>

                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        {/* <Form.Item
                            name="address_street"
                            label="Street Address"
                            className="md:col-span-2"
                        >
                            <Input placeholder="123 Main Street" />
                        </Form.Item> */}

                        <Form.Item name="address_country" label={td("Country", { source: "en" })}>
                            <Input placeholder={td("Country", { source: "en" })} />
                        </Form.Item>

                        <Form.Item
                            name="address_postalCode"
                            label={td("Postal Code", { source: "en" })}
                        >
                            <Input placeholder={td("Postal Code", { source: "en" })} />
                        </Form.Item>
                    </div>

                    <Divider orientation="left" plain>
                        <Text type="secondary">
                            <PictureOutlined className="mr-2" />
                            {td("Location Image", { source: "en" })}
                        </Text>
                    </Divider>

                    <Form.Item
                        name="location_image"
                        label={td("Location Image", { source: "en" })}
                        valuePropName="value"
                        getValueFromEvent={(e) =>
                            Array.isArray(e) ? e : e?.fileList
                        }
                        extra={td("Shown on the expose location page", { source: "en" })}
                    >
                        <ImageUploader
                            existingUrl={
                                referenceLocation?.image_url || undefined
                            }
                            placeholder={td("Upload Location Image", { source: "en" })}
                        />
                    </Form.Item>
                </div>
            ),
        },
        {
            key: "attractions",
            forceRender: true,
            label: (
                <Badge dot={tabErrors.has("attractions")} offset={[4, 2]}>
                    <span className="flex items-center gap-2">
                        <CameraOutlined />
                        {td("Attractions", { source: "en" })}
                    </span>
                </Badge>
            ),
            children: (
                <div>
                    <Alert
                        message={td("Nearby Attractions", { source: "en" })}
                        description={td("Add points of interest near this location. Include images and descriptions for the expose PDF.", { source: "en" })}
                        type="info"
                        showIcon
                        className="mb-4"
                    />

                    <Form.List name="attractions">
                        {(fields, { add, remove }) => (
                            <div className="flex flex-col gap-y-4">
                                {fields.length === 0 ? (
                                    <Empty
                                        image={Empty.PRESENTED_IMAGE_SIMPLE}
                                        description={td("No attractions added yet", { source: "en" })}
                                    >
                                        <Button
                                            type="primary"
                                            icon={<PlusOutlined />}
                                            onClick={() =>
                                                add({
                                                    name: "",
                                                    content: "",
                                                })
                                            }
                                        >
                                            {td("Add First Attraction", { source: "en" })}
                                        </Button>
                                    </Empty>
                                ) : (
                                    <>
                                        {fields.map(
                                            ({ key, name, ...restField }) => (
                                                <Card
                                                    key={key}
                                                    size="small"
                                                    className="border-l-4 border-l-blue-500"
                                                    title={
                                                        <span className="text-sm">
                                                            Attraction{" "}
                                                            {name + 1}
                                                        </span>
                                                    }
                                                    extra={
                                                        <Button
                                                            type="text"
                                                            danger
                                                            icon={
                                                                <CloseOutlined />
                                                            }
                                                            onClick={() =>
                                                                remove(name)
                                                            }
                                                        />
                                                    }
                                                >
                                                    <Form.Item
                                                        {...restField}
                                                        name={[name, "name"]}
                                                        label={td("Attraction Name", { source: "en" })}
                                                        rules={[
                                                            {
                                                                required: true,
                                                                message:
                                                                    "Required",
                                                            },
                                                        ]}
                                                    >
                                                        <Input placeholder={td("e.g., Historic Castle", { source: "en" })} />
                                                    </Form.Item>

                                                    <Form.Item
                                                        {...restField}
                                                        name={[name, "content"]}
                                                        label={td("Description", { source: "en" })}
                                                        extra="Rich text shown on the expose PDF attraction page"
                                                    >
                                                        <HtmlEditor
                                                            key={key}
                                                            placeholder={td("Describe the attraction...", { source: "en" })}
                                                            height={180}
                                                        />
                                                    </Form.Item>

                                                    <div className="grid grid-cols-2 gap-4">
                                                        <Form.Item
                                                            {...restField}
                                                            name={[
                                                                name,
                                                                "primary_image",
                                                            ]}
                                                            label={td("Primary Image", { source: "en" })}
                                                            valuePropName="value"
                                                            getValueFromEvent={(
                                                                e,
                                                            ) =>
                                                                Array.isArray(e)
                                                                    ? e
                                                                    : e?.fileList
                                                            }
                                                        >
                                                            <ImageUploader
                                                                existingUrl={
                                                                    referenceLocation
                                                                        ?.attractions?.[
                                                                        name
                                                                    ]?.images
                                                                        ?.primary
                                                                }
                                                                placeholder={td("Primary", { source: "en" })}
                                                            />
                                                        </Form.Item>

                                                        <Form.Item
                                                            {...restField}
                                                            name={[
                                                                name,
                                                                "secondary_image",
                                                            ]}
                                                            label={td("Secondary Image", { source: "en" })}
                                                            valuePropName="value"
                                                            getValueFromEvent={(
                                                                e,
                                                            ) =>
                                                                Array.isArray(e)
                                                                    ? e
                                                                    : e?.fileList
                                                            }
                                                        >
                                                            <ImageUploader
                                                                existingUrl={
                                                                    referenceLocation
                                                                        ?.attractions?.[
                                                                        name
                                                                    ]?.images
                                                                        ?.secondary
                                                                }
                                                                placeholder={td("Secondary", { source: "en" })}
                                                            />
                                                        </Form.Item>
                                                    </div>
                                                </Card>
                                            ),
                                        )}

                                        <Button
                                            type="dashed"
                                            onClick={() =>
                                                add({ name: "", content: "" })
                                            }
                                            block
                                            icon={<PlusOutlined />}
                                        >
                                            {td("Add Another Attraction", { source: "en" })}
                                        </Button>
                                    </>
                                )}
                            </div>
                        )}
                    </Form.List>
                </div>
            ),
        },
        {
            key: "infrastructure",
            label: (
                <Badge dot={tabErrors.has("infrastructure")} offset={[4, 2]}>
                    <span className="flex items-center gap-2">
                        <CarOutlined />
                        {td("Infrastructure", { source: "en" })}
                    </span>
                </Badge>
            ),
            children: (
                <div>
                    <div className="mb-4">
                        <Alert
                            message={td("Nearby Infrastructure", { source: "en" })}
                            description={td("Add hospitals, shopping centers, schools, and other key infrastructure with travel times.", { source: "en" })}
                            type="info"
                            showIcon
                        />
                    </div>

                    <Form.List name="infrastructure">
                        {(fields, { add, remove }) => (
                            <div className="flex flex-col gap-y-4">
                                {fields.length === 0 ? (
                                    <Empty
                                        image={Empty.PRESENTED_IMAGE_SIMPLE}
                                        description={td("No infrastructure added yet", { source: "en" })}
                                    >
                                        <Button
                                            type="primary"
                                            icon={<PlusOutlined />}
                                            onClick={() =>
                                                add({
                                                    infrastructure_id:
                                                        undefined,
                                                    travelTimeInMin: 0,
                                                })
                                            }
                                        >
                                            {td("Add First Item", { source: "en" })}
                                        </Button>
                                    </Empty>
                                ) : (
                                    <>
                                        {fields.map(
                                            ({ key, name, ...restField }) => (
                                                <Card
                                                    key={key}
                                                    size="small"
                                                    className="border-l-4 border-l-green-500"
                                                    title={
                                                        <span className="text-sm">
                                                            Infrastructure{" "}
                                                            {name + 1}
                                                        </span>
                                                    }
                                                    extra={
                                                        <Button
                                                            type="text"
                                                            danger
                                                            icon={
                                                                <CloseOutlined />
                                                            }
                                                            onClick={() =>
                                                                remove(name)
                                                            }
                                                        />
                                                    }
                                                >
                                                    <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                                                        <Form.Item
                                                            {...restField}
                                                            name={[
                                                                name,
                                                                "infrastructure_id",
                                                            ]}
                                                            label={td("Name", { source: "en" })}
                                                            rules={[
                                                                {
                                                                    required: true,
                                                                    message:
                                                                        "Required",
                                                                },
                                                            ]}
                                                            className="md:col-span-2"
                                                        >
                                                            <Select
                                                                options={
                                                                    infrastructureOptions
                                                                }
                                                                placeholder={td("Select infrastructure", { source: "en" })}
                                                                showSearch
                                                                optionFilterProp="label"
                                                            />
                                                        </Form.Item>

                                                        <Form.Item
                                                            {...restField}
                                                            name={[
                                                                name,
                                                                "travelTimeInMin",
                                                            ]}
                                                            label={td("Travel Time", { source: "en" })}
                                                        >
                                                            <InputNumber
                                                                min={0}
                                                                max={999}
                                                                addonAfter="min"
                                                                placeholder="0"
                                                                className="w-full"
                                                            />
                                                        </Form.Item>
                                                    </div>

                                                    <Form.Item
                                                        {...restField}
                                                        name={[name, "image"]}
                                                        label={td("Image", { source: "en" })}
                                                        valuePropName="value"
                                                        getValueFromEvent={(
                                                            e,
                                                        ) =>
                                                            Array.isArray(e)
                                                                ? e
                                                                : e?.fileList
                                                        }
                                                    >
                                                        <ImageUploader
                                                            existingUrl={
                                                                referenceLocation
                                                                    ?.infrastructure?.[
                                                                    name
                                                                ]?.image ||
                                                                infrastructureById[
                                                                    form.getFieldValue(
                                                                        [
                                                                            "infrastructure",
                                                                            name,
                                                                            "infrastructure_id",
                                                                        ],
                                                                    )
                                                                ]?.image_url ||
                                                                undefined
                                                            }
                                                            placeholder={td("Upload Image", { source: "en" })}
                                                        />
                                                    </Form.Item>
                                                </Card>
                                            ),
                                        )}

                                        <Button
                                            type="dashed"
                                            onClick={() =>
                                                add({
                                                    infrastructure_id:
                                                        undefined,
                                                    travelTimeInMin: 0,
                                                })
                                            }
                                            block
                                            icon={<PlusOutlined />}
                                        >
                                            {td("Add Another Item", { source: "en" })}
                                        </Button>
                                    </>
                                )}
                            </div>
                        )}
                    </Form.List>
                </div>
            ),
        },
        {
            key: "airports",
            label: (
                <Badge dot={tabErrors.has("airports")} offset={[4, 2]}>
                    <span className="flex items-center gap-2">
                        <RocketOutlined />
                        {td("Airports", { source: "en" })}
                    </span>
                </Badge>
            ),
            children: (
                <div>
                    <Alert
                        message={td("Nearby Airports", { source: "en" })}
                        description={td("Travel times and images for the airports configured for your company. Leave travel time blank to skip an airport for this location.", { source: "en" })}
                        type="info"
                        showIcon
                        className="mb-4"
                    />

                    {configuredAirports.length === 0 ? (
                        <Empty
                            image={Empty.PRESENTED_IMAGE_SIMPLE}
                            description={td("No airports configured yet. Add them in property configuration.", { source: "en" })}
                        />
                    ) : (
                        <div className="flex flex-col gap-y-4">
                            {configuredAirports.map((airport, index) => {
                                const savedAirport =
                                    referenceLocation?.airports?.find(
                                        (item) =>
                                            toNumericId(item.airport_id) ===
                                            airport.id,
                                    );

                                return (
                                    <Card
                                        key={airport.id}
                                        size="small"
                                        className="border-l-4 border-l-orange-500"
                                        title={
                                            <span className="text-sm">
                                                {formatAirportLabel(airport)}
                                            </span>
                                        }
                                    >
                                        <Form.Item
                                            name={[
                                                "airports",
                                                index,
                                                "airport_id",
                                            ]}
                                            hidden
                                            initialValue={airport.id}
                                        >
                                            <Input />
                                        </Form.Item>

                                        <Form.Item
                                            name={[
                                                "airports",
                                                index,
                                                "travelTimeInMin",
                                            ]}
                                            label={td("Travel Time", { source: "en" })}
                                        >
                                            <InputNumber
                                                min={0}
                                                max={999}
                                                addonAfter="min"
                                                placeholder={td("Minutes", { source: "en" })}
                                                className="w-full"
                                            />
                                        </Form.Item>

                                        <Form.Item
                                            name={[
                                                "airports",
                                                index,
                                                "image",
                                            ]}
                                            label={td("Image", { source: "en" })}
                                            valuePropName="value"
                                            getValueFromEvent={(e) =>
                                                Array.isArray(e)
                                                    ? e
                                                    : e?.fileList
                                            }
                                        >
                                            <ImageUploader
                                                existingUrl={
                                                    savedAirport?.image ||
                                                    airport.image_url ||
                                                    undefined
                                                }
                                                placeholder={td("Upload Image", { source: "en" })}
                                            />
                                        </Form.Item>
                                    </Card>
                                );
                            })}
                        </div>
                    )}
                </div>
            ),
        },
    ];

    return (
        <Drawer
            title={
                <div className="flex items-center gap-3">
                    <div className="w-10 h-10 rounded-full bg-blue-100 flex items-center justify-center">
                        <EnvironmentOutlined className="text-blue-600 text-lg" />
                    </div>
                    <div>
                        <div className="font-semibold">
                            {isEditing
                                ? "Edit Location"
                                : "Create New Location"}
                        </div>
                        <div className="text-sm text-gray-500 font-normal">
                            {isEditing
                                ? "Update location details and configuration"
                                : "Add a new project location with details"}
                        </div>
                    </div>
                </div>
            }
            open={open}
            onClose={() => !isLoading && onClose()}
            width={720}
            destroyOnClose
            footer={
                <div className="flex justify-between items-center">
                    {isUploading && (
                        <div className="flex-1 mr-4">
                            <Progress
                                percent={uploadProgress}
                                size="small"
                                status="active"
                            />
                        </div>
                    )}
                    <Space className={isUploading ? "" : "ml-auto"}>
                        <Button onClick={onClose} disabled={isLoading}>
                            {td("Cancel", { source: "en" })}
                        </Button>
                        <Button
                            type="primary"
                            loading={isLoading}
                            onClick={handleSubmit}
                            icon={
                                isLoading ? undefined : <CheckCircleOutlined />
                            }
                        >
                            {isEditing ? "Update Location" : "Create Location"}
                        </Button>
                    </Space>
                </div>
            }
        >
            <Form
                form={form}
                layout="vertical"
                requiredMark="optional"
                className="location-form"
            >
                {tabErrors.size > 0 && (
                    <Alert
                        message={td("Please fix the highlighted fields", { source: "en" })}
                        type="error"
                        showIcon
                        closable
                        onClose={() => setTabErrors(new Set())}
                        className="mb-4"
                    />
                )}
                <Tabs
                    activeKey={activeTab}
                    onChange={setActiveTab}
                    items={tabItems}
                    type="card"
                />
            </Form>
        </Drawer>
    );
};

// ============================================
// Main Component
// ============================================

const Index = ({ pageTitle, locations, filters }: IndexProps) => {
    const { t } = useTranslation();
    const { td } = useTd();
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [selectedLocation, setSelectedLocation] =
        useState<ProjectLocation | null>(null);
    const [locationToDelete, setLocationToDelete] =
        useState<ProjectLocation | null>(null);
    const [searchValue, setSearchValue] = useState(filters.search || "");

    // Delete mutation - path updates when locationToDelete changes
    const deleteMutation = useApiMutate<
        Record<string, never>,
        null,
        ApiSuccessResponse<null>
    >(
        locationToDelete
            ? route("project-locations.destroy", locationToDelete.id)
            : "",
        "DELETE",
        () => {
            setLocationToDelete(null);
            router.reload({ only: ["locations"] });
        },
    );

    // Trigger delete when locationToDelete is set
    useEffect(() => {
        if (locationToDelete && !deleteMutation.isPending) {
            deleteMutation.mutate({});
        }
    }, [locationToDelete]);

    const handleAdd = useCallback(() => {
        setSelectedLocation(null);
        setDrawerOpen(true);
    }, []);

    const handleEdit = useCallback((location: ProjectLocation) => {
        setSelectedLocation(location);
        setDrawerOpen(true);
    }, []);

    const handleClose = useCallback(() => {
        setDrawerOpen(false);
        setSelectedLocation(null);
    }, []);

    const handleSuccess = useCallback(() => {
        router.reload({ only: ["locations"] });
    }, []);

    // Delete handler - sets the location to delete, mutation triggered by useEffect
    const handleDelete = useCallback((location: ProjectLocation) => {
        setLocationToDelete(location);
    }, []);

    const handleSearch = useCallback((value: string) => {
        router.get(
            route("project-locations.index"),
            { search: value || undefined },
            { preserveState: true, preserveScroll: true },
        );
    }, []);

    // Three columns that fit without sideways scrolling (crm.reports-table-v2).
    const tableV2 =
        usePage<any>().props.featureFlags?.["crm.reports-table-v2"] === true;

    // Table columns
    const columns: TableColumnsType<ProjectLocation> = useMemo(
        () =>
            tableV2
                ? PROJECT_LOCATION_COLUMNS_V2({
                      onEdit: handleEdit,
                      onDelete: handleDelete,
                      td,
                  })
                : [
            {
                title: td("Location", { source: "en" }),
                dataIndex: "name",
                key: "name",
                render: (name: string, record) => {
                    const descriptionSnippet = truncateText(
                        getMeaningfulText(record.description),
                        90,
                    );
                    return (
                        <div className="flex items-center gap-3">
                            <Avatar
                                shape="square"
                                size={40}
                                src={record.image_url || undefined}
                                icon={<EnvironmentOutlined />}
                                className={
                                    record.image_url
                                        ? "flex-shrink-0"
                                        : "flex-shrink-0 bg-gradient-to-br from-blue-500 to-blue-600"
                                }
                            />
                            <div className="min-w-0">
                                <div className="font-medium text-gray-900 truncate">
                                    {formatLocationNameForDisplay(name)}
                                </div>
                                {descriptionSnippet && (
                                    <Tooltip
                                        title={getMeaningfulText(
                                            record.description,
                                        )}
                                    >
                                        <div className="text-xs text-gray-500 truncate max-w-[280px]">
                                            {descriptionSnippet}
                                        </div>
                                    </Tooltip>
                                )}
                            </div>
                        </div>
                    );
                },
            },
            {
                title: td("Country", { source: "en" }),
                key: "country",
                width: 130,
                render: (_, record) =>
                    record.address?.country ? (
                        <span className="text-gray-700 text-sm">
                            {record.address.country}
                        </span>
                    ) : (
                        <span className="text-gray-400 italic text-sm">
                            {td("Not set", { source: "en" })}
                        </span>
                    ),
            },
            {
                title: (
                    <span className="flex items-center justify-center gap-1.5">
                        <CameraOutlined />
                        {td("Attractions", { source: "en" })}
                    </span>
                ),
                key: "attractions_count",
                align: "center",
                width: 110,
                render: (_, record) => (
                    <span className="text-gray-700 text-sm">
                        {record.attractions?.length || 0}
                    </span>
                ),
            },
            {
                title: (
                    <span className="flex items-center justify-center gap-1.5">
                        <CarOutlined />
                        {td("Infrastructure", { source: "en" })}
                    </span>
                ),
                key: "infrastructure_count",
                align: "center",
                width: 130,
                render: (_, record) => (
                    <span className="text-gray-700 text-sm">
                        {record.infrastructure?.length || 0}
                    </span>
                ),
            },
            {
                title: (
                    <span className="flex items-center justify-center gap-1.5">
                        <RocketOutlined />
                        {td("Airports", { source: "en" })}
                    </span>
                ),
                key: "airports_count",
                align: "center",
                width: 100,
                render: (_, record) => (
                    <span className="text-gray-700 text-sm">
                        {record.airports?.length || 0}
                    </span>
                ),
            },
            {
                title: td("Updated", { source: "en" }),
                dataIndex: "updated_at",
                key: "updated_at",
                width: 120,
                render: (updated_at: string) => (
                    <span className="text-gray-500 text-sm">
                        {updated_at
                            ? formatCompanyDate(updated_at)
                            : "--"}
                    </span>
                ),
            },
            {
                title: "",
                key: "actions",
                align: "right",
                width: 60,
                render: (_, record) => {
                    const items: MenuProps["items"] = [
                        {
                            key: "edit",
                            icon: <EditOutlined />,
                            label: td("Edit", { source: "en" }),
                            onClick: () => handleEdit(record),
                        },
                        { type: "divider" },
                        {
                            key: "delete",
                            icon: <DeleteOutlined />,
                            label: (
                                <Popconfirm
                                    title={td("Delete Location", { source: "en" })}
                                    description={
                                        <span>
                                            {td("Are you sure you want to delete", { source: "en" })}{" "}
                                            <strong>
                                                {formatLocationNameForDisplay(
                                                    record.name,
                                                )}
                                            </strong>?{" "}
                                            {td("This cannot be undone.", { source: "en" })}
                                        </span>
                                    }
                                    onConfirm={() => handleDelete(record)}
                                    okText={td("Delete", { source: "en" })}
                                    cancelText={td("Cancel", { source: "en" })}
                                    okButtonProps={{ danger: true }}
                                    placement="left"
                                >
                                    <span className="text-red-600 w-full inline-block">
                                        {td("Delete", { source: "en" })}
                                    </span>
                                </Popconfirm>
                            ),
                            danger: true,
                        },
                    ];

                    return (
                        <div onClick={(e) => e.stopPropagation()}>
                            <Dropdown
                                menu={{ items }}
                                trigger={["click"]}
                                placement="bottomRight"
                            >
                                <Button
                                    type="text"
                                    icon={<MoreOutlined />}
                                    className="text-gray-400 hover:text-gray-600"
                                />
                            </Dropdown>
                        </div>
                    );
                },
            },
        ],
        [tableV2, handleEdit, handleDelete, td],
    );

    return (
        <>
            <PageLayout
                title={pageTitle}
                breadcrumbs={[
                    {
                        name: t("app.menu.projects"),
                        url: route("developer-projects.index"),
                    },
                    { name: t("app.project_locations.locations") },
                ]}
            >
                <div className="max-w-7xl mx-auto flex flex-col gap-y-4">
                    {/* Toolbar */}
                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        <div>
                            <Title level={4} className="!mb-1">
                                {td("Project Locations", { source: "en" })}
                            </Title>
                            <Text type="secondary">
                                {td("Manage locations for your developer projects and expose configurations", { source: "en" })}
                            </Text>
                        </div>
                        <div className="flex items-center gap-3">
                            <Input.Search
                                placeholder={td("Search locations...", { source: "en" })}
                                allowClear
                                value={searchValue}
                                onChange={(e) =>
                                    setSearchValue(e.target.value)
                                }
                                onSearch={handleSearch}
                                style={{ width: 260 }}
                            />
                            <Button
                                type="primary"
                                icon={<PlusOutlined />}
                                onClick={handleAdd}
                            >
                                {td("New Location", { source: "en" })}
                            </Button>
                        </div>
                    </div>

                    {/* Table */}
                    {locations.total === 0 ? (
                        <div className="bg-white rounded-lg border border-gray-200 py-12">
                            <Empty
                                image={Empty.PRESENTED_IMAGE_SIMPLE}
                                description={
                                    <span className="text-gray-500">
                                        {filters.search
                                            ? td("No locations match your search", { source: "en" })
                                            : td("No locations created yet", { source: "en" })}
                                    </span>
                                }
                            >
                                {filters.search ? (
                                    <Button
                                        onClick={() => {
                                            setSearchValue("");
                                            handleSearch("");
                                        }}
                                    >
                                        {td("Clear search", { source: "en" })}
                                    </Button>
                                ) : (
                                    <Button
                                        type="primary"
                                        icon={<PlusOutlined />}
                                        onClick={handleAdd}
                                    >
                                        {td("Create Your First Location", { source: "en" })}
                                    </Button>
                                )}
                            </Empty>
                        </div>
                    ) : (
                        <DataTable
                            columns={columns}
                            dataSource={locations.data}
                            containerClassName={tableV2 ? "dr-table-v2" : undefined}
                            tableLayout={tableV2 ? "fixed" : undefined}
                            stickyActionsColumn={!tableV2}
                            rowKey="id"
                            onRow={(record) => ({
                                onClick: () => handleEdit(record),
                                className: "cursor-pointer",
                            })}
                            paginationData={{
                                current_page: locations.current_page,
                                last_page: locations.last_page,
                                per_page: locations.per_page,
                                total: locations.total,
                                from: null,
                                to: null,
                            }}
                            onPageChange={(page) => {
                                router.get(
                                    route("project-locations.index"),
                                    { ...filters, page },
                                    {
                                        preserveState: true,
                                        preserveScroll: true,
                                    },
                                );
                            }}
                            size="middle"
                            scroll={
                                tableV2
                                    ? { y: "calc(100vh - 320px)" }
                                    : { x: 800, y: "calc(100vh - 320px)" }
                            }
                        />
                    )}
                </div>
            </PageLayout>

            {/* Create/Edit Drawer */}
            <LocationFormDrawer
                open={drawerOpen}
                onClose={handleClose}
                location={selectedLocation}
                onSuccess={handleSuccess}
                td={td}
            />

            {/* Custom styles */}
            <style>{`
                .location-uploader .ant-upload-list-item {
                    border-radius: 8px;
                }
                .location-uploader .ant-upload.ant-upload-select {
                    width: 120px !important;
                    height: 80px !important;
                }
                .location-form .ant-tabs-nav {
                    margin-bottom: 24px;
                }
            `}</style>
        </>
    );
};

Index.layout = (page: React.ReactNode) => (
    <DashboardLayout>{page}</DashboardLayout>
);

export default Index;

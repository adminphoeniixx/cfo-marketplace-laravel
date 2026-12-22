<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import PageHeader from '@/components/admin/PageHeader.vue';
import PBadge from '@/components/admin/PBadge.vue';
import PButton from '@/components/admin/PButton.vue';
import PCard from '@/components/admin/PCard.vue';
import PCheckbox from '@/components/admin/PCheckbox.vue';
import PModal from '@/components/admin/PModal.vue';
import PSelect from '@/components/admin/PSelect.vue';
import PTextarea from '@/components/admin/PTextarea.vue';
import PTextField from '@/components/admin/PTextField.vue';
import { number } from '@/lib/format';

type DeliveryPartner = {
    id: number;
    name: string;
    code: string;
    tracking_url: string | null;
    support_phone: string | null;
    driver: string | null;
    credentials_set: string[];
    /** Non-secret connection fields (pickup address, environment), with values. */
    settings: Record<string, string>;
    connected_at: string | null;
    connection_error: string | null;
    notes: string | null;
    is_active: boolean;
    position: number;
    orders_count: number;
};

const props = defineProps<{
    settings: Record<string, string>;
    deliveryPartners: DeliveryPartner[];
    unlistedPartners: string[];
    autoCouriers: { default: string; backup: string; fulfil: boolean };
    courierDrivers: Record<
        string,
        {
            label: string;
            fields: Record<
                string,
                {
                    label: string;
                    secret: boolean;
                    help: string;
                    options?: Record<string, string>;
                }
            >;
        }
    >;
    scheduler: {
        last_run_at: string | null;
        seconds_ago: number | null;
        healthy: boolean;
    };
}>();

/** "42 seconds ago", "6 minutes ago" — or nothing, if it has never run. */
const schedulerAge = () => {
    const seconds = props.scheduler.seconds_ago;

    if (seconds === null) {
        return 'never';
    }

    if (seconds < 90) {
        return `${seconds} second${seconds === 1 ? '' : 's'} ago`;
    }

    const minutes = Math.round(seconds / 60);

    return minutes < 90
        ? `${minutes} minute${minutes === 1 ? '' : 's'} ago`
        : `${Math.round(minutes / 60)} hour${Math.round(minutes / 60) === 1 ? '' : 's'} ago`;
};

const form = useForm({
    store_name: props.settings.store_name ?? '',
    store_email: props.settings.store_email ?? '',
    store_phone: props.settings.store_phone ?? '',
    support_chat_url: props.settings.support_chat_url ?? '',
    support_chat_provider: props.settings.support_chat_provider ?? '',
    support_hours: props.settings.support_hours ?? '',
    seller_onboarding_url: props.settings.seller_onboarding_url ?? '',
    currency: props.settings.currency ?? 'INR',
    weight_unit: props.settings.weight_unit ?? 'kg',
    order_prefix: props.settings.order_prefix ?? '#',
    default_commission: props.settings.default_commission ?? '10',
    auto_approve_vendors: props.settings.auto_approve_vendors === '1',
    auto_approve_cancellations:
        props.settings.auto_approve_cancellations === '1',
    low_stock_threshold: props.settings.low_stock_threshold ?? '5',
    address: props.settings.address ?? '',
    legal_name: props.settings.legal_name ?? '',
    gst_number: props.settings.gst_number ?? '',
    gst_state: props.settings.gst_state ?? '',
    commission_gst_rate: props.settings.commission_gst_rate ?? '18',
    invoice_prefix: props.settings.invoice_prefix ?? 'INV',
    commission_invoice_prefix:
        props.settings.commission_invoice_prefix ?? 'COM',
});

const submit = () => form.put('/admin/settings', { preserveScroll: true });

/* ------------------------------------------------------ delivery partners */
const showPartner = ref(false);
const editingPartner = ref<DeliveryPartner | null>(null);

const partnerForm = useForm<{
    name: string;
    tracking_url: string;
    support_phone: string;
    notes: string;
    is_active: boolean;
    position: number;
    driver: string;
    credentials: Record<string, string>;
}>({
    name: '',
    tracking_url: '',
    support_phone: '',
    notes: '',
    is_active: true,
    position: 0,
    driver: '',
    credentials: {},
});

/** The fields the chosen courier asks for, or none for a link-only partner. */
const driverFields = computed(() =>
    partnerForm.driver
        ? (props.courierDrivers[partnerForm.driver]?.fields ?? {})
        : {},
);

/** Already stored, so the input can say so instead of showing the secret. */
const alreadySet = (key: string) =>
    (editingPartner.value?.credentials_set ?? []).includes(key);

/** "Shadowfax · Staging" — which API this row talks to, without opening it. */
const connectionLabel = (partner: DeliveryPartner) => {
    if (!partner.driver) {
        return null;
    }

    const driver = props.courierDrivers[partner.driver];
    const env = driver?.fields.environment?.options;

    if (!env) {
        return `API · ${driver?.label ?? partner.driver}`;
    }

    return partner.settings?.environment === 'staging'
        ? 'API · Staging (test)'
        : 'API · Production';
};

const testPartner = (partner: DeliveryPartner) =>
    router.post(
        `/admin/settings/delivery-partners/${partner.id}/test`,
        {},
        { preserveScroll: true },
    );

/** Ask this courier to collect whatever is booked and still on the table. */
const pickupPartner = (partner: DeliveryPartner) =>
    router.post(
        `/admin/settings/delivery-partners/${partner.id}/pickup`,
        {},
        { preserveScroll: true },
    );

const autoForm = useForm({ ...props.autoCouriers });

const bookableOptions = computed(() => [
    { value: '', label: 'None' },
    ...props.deliveryPartners
        .filter((partner) => partner.is_active && partner.connected_at)
        .map((partner) => ({ value: String(partner.id), label: partner.name })),
]);

const saveAutoCouriers = () =>
    autoForm.put('/admin/settings/automatic-couriers', {
        preserveScroll: true,
    });

const openPartner = (partner: DeliveryPartner | null) => {
    editingPartner.value = partner;
    partnerForm.clearErrors();

    Object.assign(partnerForm, {
        name: partner?.name ?? '',
        tracking_url: partner?.tracking_url ?? '',
        support_phone: partner?.support_phone ?? '',
        notes: partner?.notes ?? '',
        is_active: partner?.is_active ?? true,
        position: partner?.position ?? 0,
        driver: partner?.driver ?? '',
        // Secrets are never prefilled — a secret is written once and shown back
        // as the fact that it exists. Everything else opens as it is stored.
        credentials: { ...(partner?.settings ?? {}) },
    });

    showPartner.value = true;
};

const submitPartner = () => {
    const onSuccess = () => (showPartner.value = false);

    if (editingPartner.value) {
        partnerForm.put(
            `/admin/settings/delivery-partners/${editingPartner.value.id}`,
            { preserveScroll: true, onSuccess },
        );

        return;
    }

    partnerForm.post('/admin/settings/delivery-partners', {
        preserveScroll: true,
        onSuccess,
    });
};

const togglePartner = (partner: DeliveryPartner) =>
    router.patch(
        `/admin/settings/delivery-partners/${partner.id}/toggle`,
        {},
        { preserveScroll: true },
    );

const destroyPartner = (partner: DeliveryPartner) =>
    router.delete(`/admin/settings/delivery-partners/${partner.id}`, {
        preserveScroll: true,
    });
</script>

<template>
    <Head title="Store settings" />

    <form @submit.prevent="submit">
        <PageHeader
            title="Store settings"
            subtitle="Defaults used across the admin and storefront"
        >
            <template #actions>
                <PButton
                    type="submit"
                    variant="primary"
                    :loading="form.processing"
                    :disabled="form.processing"
                    >Save settings</PButton
                >
            </template>
        </PageHeader>

        <!--
        | Whether anything runs on its own. Courier tracking, and everything
        | scheduled after it, happens only because a process inside the web
        | container calls `schedule:run` every minute — and until this line
        | existed, knowing whether it did meant reading a Dockerfile.
        -->
        <div
            class="mb-4 flex items-center gap-2 rounded-lg border px-3 py-2 text-[13px]"
            :class="
                scheduler.healthy
                    ? 'border-[#e3e3e3] bg-white text-[#616161] dark:border-[#2a2a2a] dark:bg-[#232323] dark:text-[#b5b5b5]'
                    : 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200'
            "
        >
            <span
                class="size-2 shrink-0 rounded-full"
                :class="scheduler.healthy ? 'bg-emerald-500' : 'bg-amber-500'"
            />
            <span>
                <strong>Background jobs</strong> — last ran
                {{ schedulerAge() }}.
                <template v-if="!scheduler.healthy">
                    Courier tracking and anything else on a schedule is not
                    running. Check that the web container is up and that
                    <code>WITH_SCHEDULER</code> is not set to false.
                </template>
            </span>
        </div>

        <div class="grid gap-4 lg:grid-cols-3">
            <div class="min-w-0 space-y-4 lg:col-span-2">
                <PCard title="Store profile">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <PTextField
                            v-model="form.store_name"
                            label="Store name"
                            required
                            :error="form.errors.store_name"
                        />
                        <PTextField
                            v-model="form.store_email"
                            label="Support email"
                            type="email"
                            required
                            :error="form.errors.store_email"
                        />
                        <PTextField
                            v-model="form.store_phone"
                            label="Support phone"
                            :error="form.errors.store_phone"
                        />
                        <PTextField
                            v-model="form.support_chat_url"
                            label="Support chat link"
                            placeholder="https://wa.me/919000000000"
                            help-text="Where “Need help with this order” goes in the shopper app."
                            :error="form.errors.support_chat_url"
                        />
                        <PTextField
                            v-model="form.support_chat_provider"
                            label="Chat provider"
                            placeholder="whatsapp"
                            help-text="Named beside the chat button. Ignored while there is no chat link."
                            :error="form.errors.support_chat_provider"
                        />
                        <PTextField
                            v-model="form.support_hours"
                            label="Support hours"
                            placeholder="Every day, 9am to 9pm"
                            help-text="Shown under the phone number on the app's help screen."
                            :error="form.errors.support_hours"
                        />
                        <PTextField
                            v-model="form.seller_onboarding_url"
                            label="Sell with us link"
                            placeholder="https://sell.example.com"
                            help-text="Where “Sell on this marketplace” goes in the shopper app."
                            :error="form.errors.seller_onboarding_url"
                        />
                        <PTextField
                            v-model="form.order_prefix"
                            label="Order number prefix"
                            required
                            :error="form.errors.order_prefix"
                        />
                        <div class="sm:col-span-2">
                            <PTextarea
                                v-model="form.address"
                                label="Business address"
                                :rows="3"
                                :error="form.errors.address"
                            />
                        </div>
                    </div>
                </PCard>

                <!--
                | In the wide column on purpose. Each row carries up to five
                | actions and, for a connected courier, the courier's own
                | reason for refusing — in the side column that squeezed the
                | name to "S…" and the reason to one word per line.
                -->
                <PCard
                    title="Delivery partners"
                    subtitle="Couriers staff can pick when fulfilling an order"
                >
                    <template #actions>
                        <PButton size="slim" @click="openPartner(null)">
                            Add partner
                        </PButton>
                    </template>

                    <form
                        class="mb-4 space-y-3 rounded-lg bg-[#f7f7f7] p-3 dark:bg-[#262626]"
                        @submit.prevent="saveAutoCouriers"
                    >
                        <p class="text-xs text-[#616161] dark:text-[#b5b5b5]">
                            When an order is marked packed without a courier,
                            the default books the parcel. If it does not deliver
                            to that pincode or refuses, the backup is tried.
                        </p>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <PSelect
                                v-model="autoForm.default"
                                label="Default courier"
                                :options="bookableOptions"
                                :error="autoForm.errors.default"
                            />
                            <PSelect
                                v-model="autoForm.backup"
                                label="Backup courier"
                                :options="bookableOptions"
                                :error="autoForm.errors.backup"
                            />
                        </div>
                        <PCheckbox
                            v-model="autoForm.fulfil"
                            :disabled="!autoForm.default"
                            label="Fulfil new orders automatically"
                            help-text="About 30 minutes after an app order is confirmed (cash on delivery, or paid online), a real parcel is booked and the order is marked shipped. The customer can no longer cancel it in the app. Orders placed before you switch this on are not touched."
                        />
                        <PButton
                            type="submit"
                            size="slim"
                            :loading="autoForm.processing"
                            >Save couriers</PButton
                        >
                    </form>

                    <p
                        v-if="unlistedPartners.length"
                        class="mb-3 text-xs text-[#8a8a8a]"
                    >
                        Also on past orders, but not in this list:
                        {{ unlistedPartners.join(', ') }}
                    </p>

                    <ul
                        v-if="deliveryPartners.length"
                        class="divide-y divide-[#f0f0f0] dark:divide-[#2a2a2a]"
                    >
                        <li
                            v-for="partner in deliveryPartners"
                            :key="partner.id"
                            class="py-3 first:pt-0 last:pb-0"
                        >
                            <div
                                class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2"
                            >
                                <div class="min-w-0 flex-1 basis-56">
                                    <p
                                        class="flex flex-wrap items-center gap-x-2 gap-y-1 text-[13px] font-medium text-[#303030] dark:text-[#e3e3e3]"
                                    >
                                        <span>{{ partner.name }}</span>
                                        <PBadge
                                            v-if="!partner.is_active"
                                            tone="neutral"
                                            >Hidden</PBadge
                                        >
                                        <!--
                                        | Three states worth telling apart: not
                                        | connected at all, connected and
                                        | proven, and credentials nobody has
                                        | proven — which is exactly how a
                                        | courier that accepts a booking and
                                        | delivers nothing looks.
                                        -->
                                        <PBadge
                                            v-if="
                                                partner.driver &&
                                                partner.connected_at
                                            "
                                            tone="success"
                                            >Connected</PBadge
                                        >
                                        <PBadge
                                            v-else-if="
                                                partner.driver &&
                                                partner.connection_error
                                            "
                                            tone="critical"
                                            >Not connected</PBadge
                                        >
                                        <PBadge
                                            v-else-if="partner.driver"
                                            tone="warning"
                                            >Untested</PBadge
                                        >
                                    </p>
                                    <p class="mt-0.5 text-xs text-[#8a8a8a]">
                                        <template
                                            v-if="connectionLabel(partner)"
                                        >
                                            {{ connectionLabel(partner) }} ·
                                        </template>
                                        {{
                                            partner.tracking_url
                                                ? 'Tracking link set'
                                                : partner.driver === 'shipway'
                                                  ? 'Tracking link set per parcel'
                                                  : 'No tracking link'
                                        }}
                                        · {{ number(partner.orders_count) }}
                                        shipment(s)
                                        <template v-if="partner.support_phone">
                                            · {{ partner.support_phone }}
                                        </template>
                                    </p>
                                </div>

                                <div class="flex flex-wrap gap-1.5">
                                    <PButton
                                        size="slim"
                                        @click="openPartner(partner)"
                                        >Edit</PButton
                                    >
                                    <PButton
                                        v-if="partner.driver"
                                        size="slim"
                                        @click="testPartner(partner)"
                                        >Test</PButton
                                    >
                                    <!--
                                    | The morning run books a van every day;
                                    | this is the afternoon somebody packs
                                    | twenty more and does not want them
                                    | sitting until tomorrow.
                                    -->
                                    <PButton
                                        v-if="partner.driver"
                                        size="slim"
                                        @click="pickupPartner(partner)"
                                        >Pickup</PButton
                                    >
                                    <PButton
                                        size="slim"
                                        @click="togglePartner(partner)"
                                    >
                                        {{
                                            partner.is_active
                                                ? 'Hide'
                                                : 'Activate'
                                        }}
                                    </PButton>
                                    <PButton
                                        size="slim"
                                        variant="critical"
                                        :disabled="partner.orders_count > 0"
                                        @click="destroyPartner(partner)"
                                        >Delete</PButton
                                    >
                                </div>
                            </div>

                            <!-- Full width, so the reason reads as a sentence. -->
                            <p
                                v-if="partner.connection_error"
                                class="mt-2 rounded-md bg-[#fff1f0] px-2.5 py-1.5 text-xs text-[#8e1f0b] dark:bg-[#3a1512] dark:text-[#ffb4a8]"
                            >
                                {{ partner.connection_error }}
                            </p>
                        </li>
                    </ul>

                    <p v-else class="text-[13px] text-[#8a8a8a]">
                        No delivery partners yet.
                    </p>
                </PCard>

                <!--
                | Who the marketplace is on its own invoice.
                |
                | The commission invoice is the one document the marketplace
                | issues in its own name — every other invoice on the platform
                | belongs to a seller. That makes this the registered company,
                | not the brand: the two are often different strings and only
                | one of them may appear on a tax invoice. Until the GSTIN is
                | filled in, commission invoices are not raised at all.
                -->
                <PCard
                    title="Invoicing"
                    subtitle="The marketplace's own identity on the commission invoices it raises against sellers"
                >
                    <div class="grid gap-3 sm:grid-cols-2">
                        <PTextField
                            v-model="form.legal_name"
                            label="Registered company name"
                            placeholder="As on the GST certificate"
                            :error="form.errors.legal_name"
                        />
                        <PTextField
                            v-model="form.gst_number"
                            label="Marketplace GSTIN"
                            placeholder="15 characters"
                            :error="form.errors.gst_number"
                        />
                        <PTextField
                            v-model="form.gst_state"
                            label="State of registration"
                            placeholder="Decides CGST + SGST or IGST"
                            :error="form.errors.gst_state"
                        />
                        <PTextField
                            v-model="form.commission_gst_rate"
                            label="GST on commission (%)"
                            required
                            :error="form.errors.commission_gst_rate"
                        />
                        <PTextField
                            v-model="form.invoice_prefix"
                            label="Seller invoice prefix"
                            required
                            :error="form.errors.invoice_prefix"
                        />
                        <PTextField
                            v-model="form.commission_invoice_prefix"
                            label="Commission invoice prefix"
                            required
                            :error="form.errors.commission_invoice_prefix"
                        />
                        <p
                            class="text-xs text-[#616161] sm:col-span-2 dark:text-[#b5b5b5]"
                        >
                            Leave the GSTIN empty and no commission invoice is
                            raised — payouts still settle, they just carry no
                            paper. An invoice already issued keeps the details
                            it was issued with.
                        </p>
                    </div>
                </PCard>

                <PCard title="Regional">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <PSelect
                            v-model="form.currency"
                            label="Currency"
                            :options="[
                                { value: 'INR', label: 'Indian Rupee (₹)' },
                                { value: 'USD', label: 'US Dollar ($)' },
                                { value: 'EUR', label: 'Euro (€)' },
                                { value: 'GBP', label: 'Pound Sterling (£)' },
                            ]"
                            :error="form.errors.currency"
                        />
                        <PSelect
                            v-model="form.weight_unit"
                            label="Weight unit"
                            :options="[
                                { value: 'kg', label: 'Kilograms (kg)' },
                                { value: 'g', label: 'Grams (g)' },
                                { value: 'lb', label: 'Pounds (lb)' },
                            ]"
                            :error="form.errors.weight_unit"
                        />
                    </div>
                </PCard>

                <PCard title="Store defaults">
                    <div class="space-y-3">
                        <PTextField
                            v-model="form.default_commission"
                            label="Default commission"
                            type="number"
                            step="0.01"
                            min="0"
                            max="100"
                            suffix="%"
                            required
                            :error="form.errors.default_commission"
                            help-text="Applied to new vendors unless overridden."
                        />
                        <PCheckbox
                            v-model="form.auto_approve_vendors"
                            label="Auto-approve new vendor applications"
                            help-text="Skip manual review when a vendor signs up."
                        />
                    </div>
                </PCard>
            </div>

            <div class="space-y-4">
                <PCard title="Inventory">
                    <PTextField
                        v-model="form.low_stock_threshold"
                        label="Low stock threshold"
                        type="number"
                        min="0"
                        required
                        :error="form.errors.low_stock_threshold"
                        help-text="Default alert level for new products."
                    />
                </PCard>

                <PCard title="Order handling">
                    <PCheckbox
                        v-model="form.auto_approve_cancellations"
                        label="Auto-approve cancellations"
                        help-text="Immediately approve customer cancellation requests on unfulfilled orders."
                    />
                </PCard>

                <PCard title="Related">
                    <div class="space-y-1.5">
                        <PButton href="/admin/taxes" size="slim" full-width
                            >Tax settings</PButton
                        >
                        <PButton href="/admin/shipping" size="slim" full-width
                            >Shipping settings</PButton
                        >
                        <PButton href="/settings/profile" size="slim" full-width
                            >Your profile</PButton
                        >
                    </div>
                </PCard>
            </div>
        </div>
    </form>

    <PModal
        :open="showPartner"
        :title="
            editingPartner ? 'Edit delivery partner' : 'Add delivery partner'
        "
        size="small"
        @close="showPartner = false"
    >
        <div class="space-y-3">
            <PTextField
                v-model="partnerForm.name"
                label="Name"
                required
                placeholder="Delhivery, Blue Dart…"
                :error="partnerForm.errors.name"
                help-text="Renaming updates past orders shipped with this partner."
            />
            <PTextField
                v-model="partnerForm.tracking_url"
                label="Tracking URL"
                placeholder="https://courier.com/track/{tracking}"
                :error="partnerForm.errors.tracking_url"
                help-text="Use {tracking} where the tracking number goes. Leave blank for none."
            />
            <PTextField
                v-model="partnerForm.support_phone"
                label="Support phone"
                :error="partnerForm.errors.support_phone"
            />

            <!--
            | Connecting a courier is two separate things: credentials, and
            | code that knows that courier's API. Only the drivers listed here
            | have the second, so a partner with none stays what every partner
            | used to be — a label, a link and a phone number.
            -->
            <PSelect
                v-model="partnerForm.driver"
                label="Connection"
                :options="[
                    { value: '', label: 'Not connected — tracking link only' },
                    ...Object.entries(courierDrivers).map(([value, d]) => ({
                        value,
                        label: d.label,
                    })),
                ]"
                :error="partnerForm.errors.driver"
                help-text="Connected couriers book the waybill themselves and report their own scans."
            />

            <div
                v-if="partnerForm.driver"
                class="space-y-3 rounded-lg bg-[#f7f7f7] p-3 dark:bg-[#282828]"
            >
                <template v-for="(field, key) in driverFields" :key="key">
                    <PSelect
                        v-if="field.options"
                        v-model="partnerForm.credentials[key]"
                        :label="field.label"
                        :options="
                            Object.entries(field.options).map(
                                ([value, label]) => ({ value, label }),
                            )
                        "
                        :help-text="field.help"
                    />
                    <PTextField
                        v-else
                        v-model="partnerForm.credentials[key]"
                        :label="field.label"
                        :autocomplete="field.secret ? 'new-password' : 'off'"
                        :type="field.secret ? 'password' : 'text'"
                        :placeholder="
                            field.secret && alreadySet(key)
                                ? '•••••••• saved — leave blank to keep'
                                : ''
                        "
                        :help-text="field.help"
                    />
                </template>
                <p class="text-xs text-[#8a8a8a]">
                    Stored encrypted. Save, then press Test — nothing is shipped
                    by testing.
                </p>
            </div>
            <PTextarea
                v-model="partnerForm.notes"
                label="Notes"
                :rows="2"
                :error="partnerForm.errors.notes"
                placeholder="Pickup cut-off, serviceable pin codes…"
            />
            <PTextField
                v-model="partnerForm.position"
                label="Sort order"
                type="number"
                min="0"
                :error="partnerForm.errors.position"
            />
            <PCheckbox
                v-model="partnerForm.is_active"
                label="Available when fulfilling orders"
                help-text="Hidden partners stay on past orders but cannot be picked."
            />
        </div>

        <template #footer>
            <PButton @click="showPartner = false">Cancel</PButton>
            <PButton
                variant="primary"
                :loading="partnerForm.processing"
                @click="submitPartner"
            >
                {{ editingPartner ? 'Save' : 'Add partner' }}
            </PButton>
        </template>
    </PModal>
</template>

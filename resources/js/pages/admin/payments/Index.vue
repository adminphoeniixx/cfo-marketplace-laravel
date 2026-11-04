<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import MetricCard from '@/components/admin/MetricCard.vue';
import PageHeader from '@/components/admin/PageHeader.vue';
import PBadge from '@/components/admin/PBadge.vue';
import PButton from '@/components/admin/PButton.vue';
import PCard from '@/components/admin/PCard.vue';
import PCheckbox from '@/components/admin/PCheckbox.vue';
import PEmptyState from '@/components/admin/PEmptyState.vue';
import PModal from '@/components/admin/PModal.vue';
import PSelect from '@/components/admin/PSelect.vue';
import PTable from '@/components/admin/PTable.vue';
import PTextarea from '@/components/admin/PTextarea.vue';
import PTextField from '@/components/admin/PTextField.vue';
import { compactCurrency, currency, number } from '@/lib/format';

type Method = {
    id: number;
    name: string;
    code: string;
    description: string | null;
    icon: string | null;
    glyph: string;
    is_active: boolean;
    position: number;
    orders_count: number;
    revenue: number;
};

type Gateway = {
    id: number;
    driver: string;
    name: string;
    mode: 'test' | 'live';
    is_active: boolean;
    is_complete: boolean;
    credentials_set: string[];
    connected_at: string | null;
    connection_error: string | null;
    webhook_url: string;
    payments_count: number;
    payments_amount: number;
};

type GatewayField = {
    label: string;
    secret: boolean;
    public: boolean;
    required: boolean;
    help: string;
};

type GatewayDriver = {
    label: string;
    has_modes: boolean;
    docs: string;
    fields: Record<string, GatewayField>;
};

const props = defineProps<{
    gateways: Gateway[];
    gatewayDrivers: Record<string, GatewayDriver>;
    methods: Method[];
    unlisted: string[];
    summary: {
        total: number;
        active: number;
        orders: number;
        revenue: number;
    };
}>();

const show = ref(false);
const editing = ref<Method | null>(null);

const form = useForm({
    name: '',
    description: '',
    icon: '',
    is_active: true,
    position: 0,
});

const open = (method: Method | null) => {
    editing.value = method;
    form.clearErrors();

    Object.assign(form, {
        name: method?.name ?? '',
        description: method?.description ?? '',
        icon: method?.icon ?? '',
        is_active: method?.is_active ?? true,
        position: method?.position ?? 0,
    });

    show.value = true;
};

const submit = () => {
    const onSuccess = () => (show.value = false);

    if (editing.value) {
        form.put(`/admin/payments/${editing.value.id}`, {
            preserveScroll: true,
            onSuccess,
        });

        return;
    }

    form.post('/admin/payments', { preserveScroll: true, onSuccess });
};

const toggle = (method: Method) =>
    router.patch(
        `/admin/payments/${method.id}/toggle`,
        {},
        { preserveScroll: true },
    );

const destroy = (method: Method) =>
    router.delete(`/admin/payments/${method.id}`, { preserveScroll: true });

/*
| Gateways. One row per gateway the code can speak; at most one is on, because
| the app opens one checkout SDK. Keys are never sent to this page — only which
| fields hold something — so the form starts blank and a blank keeps what is
| stored.
*/
const activeGateway = computed(() => props.gateways.find((g) => g.is_active));

const showGateway = ref(false);
const editingGateway = ref<Gateway | null>(null);

const gatewayForm = useForm<{
    mode: string;
    credentials: Record<string, string>;
}>({
    mode: 'test',
    credentials: {},
});

const gatewayDriver = computed(() =>
    editingGateway.value
        ? props.gatewayDrivers[editingGateway.value.driver]
        : null,
);

const gatewayFieldSet = (key: string) =>
    (editingGateway.value?.credentials_set ?? []).includes(key);

const openGateway = (gateway: Gateway) => {
    editingGateway.value = gateway;
    gatewayForm.clearErrors();

    Object.assign(gatewayForm, {
        mode: gateway.mode,
        // Never prefilled: a secret is written once and shown back as the
        // fact that it exists.
        credentials: {},
    });

    showGateway.value = true;
};

const submitGateway = () => {
    if (!editingGateway.value) {
        return;
    }

    gatewayForm.put(`/admin/payment-gateways/${editingGateway.value.id}`, {
        preserveScroll: true,
        onSuccess: () => (showGateway.value = false),
    });
};

const toggleGateway = (gateway: Gateway) =>
    router.patch(
        `/admin/payment-gateways/${gateway.id}/toggle`,
        {},
        { preserveScroll: true },
    );

const testGateway = (gateway: Gateway) =>
    router.post(
        `/admin/payment-gateways/${gateway.id}/test`,
        {},
        { preserveScroll: true },
    );

const copied = ref<number | null>(null);

const copyWebhook = async (gateway: Gateway) => {
    try {
        await navigator.clipboard.writeText(gateway.webhook_url);
        copied.value = gateway.id;
        setTimeout(() => (copied.value = null), 1500);
    } catch {
        // Clipboard refused (insecure origin); the URL is on screen to select.
    }
};
</script>

<template>
    <Head title="Payment methods" />

    <PageHeader
        title="Payment methods"
        subtitle="What buyers can pay with, and what staff can pick when raising an order"
    >
        <template #actions>
            <PButton variant="primary" @click="open(null)">
                Add method
            </PButton>
        </template>
    </PageHeader>

    <div class="mb-4 grid gap-3 sm:grid-cols-4">
        <MetricCard label="Methods" :value="number(summary.total)" />
        <MetricCard label="Active" :value="number(summary.active)" />
        <MetricCard label="Orders paid" :value="number(summary.orders)" />
        <MetricCard
            label="Revenue"
            :value="compactCurrency(summary.revenue)"
            caption="excludes cancelled"
        />
    </div>

    <PCard
        title="Payment gateways"
        subtitle="Which gateway takes online payments. Only one can be on at a time — switching one on switches the others off."
        class="mb-4"
    >
        <!--
        | No gateway on is not a neutral state: online orders are then marked
        | paid the moment they are placed, with no money collected. Said
        | plainly, because that is how it went unnoticed in production.
        -->
        <div
            v-if="!activeGateway"
            class="mb-3 rounded-lg bg-[#fff1c9] px-3 py-2 text-xs text-[#5e4200] dark:bg-[#5e4200] dark:text-[#fff1c9]"
        >
            <strong>No gateway is on.</strong> Online orders (UPI, cards, net
            banking) are being marked <em>paid</em> without any money being
            collected. Add keys to a gateway, press Test, then switch it on.
        </div>

        <ul class="divide-y divide-[#f0f0f0] dark:divide-[#2a2a2a]">
            <li
                v-for="gateway in gateways"
                :key="gateway.id"
                class="flex flex-wrap items-center gap-3 py-2.5 first:pt-0 last:pb-0"
            >
                <div class="min-w-0 flex-1">
                    <p
                        class="flex flex-wrap items-center gap-x-2 gap-y-1 text-[13px] font-medium text-[#303030] dark:text-[#e3e3e3]"
                    >
                        <span class="min-w-0 truncate">{{ gateway.name }}</span>
                        <PBadge v-if="gateway.is_active" tone="success" dot
                            >On</PBadge
                        >
                        <PBadge v-else tone="neutral">Off</PBadge>
                        <PBadge
                            v-if="gateway.is_complete"
                            :tone="
                                gateway.mode === 'live' ? 'info' : 'attention'
                            "
                        >
                            {{ gateway.mode === 'live' ? 'Live' : 'Test mode' }}
                        </PBadge>
                        <PBadge v-if="!gateway.is_complete" tone="warning"
                            >No keys</PBadge
                        >
                        <PBadge v-else-if="gateway.connected_at" tone="success"
                            >Keys verified</PBadge
                        >
                        <PBadge v-else tone="warning">Untested</PBadge>
                    </p>
                    <p class="text-xs text-[#8a8a8a]">
                        {{ number(gateway.payments_count) }} payment(s) ·
                        {{ currency(gateway.payments_amount) }} collected
                    </p>
                    <p
                        class="flex min-w-0 items-center gap-1.5 text-xs text-[#8a8a8a]"
                    >
                        <span class="shrink-0">Webhook:</span>
                        <code class="min-w-0 truncate select-all">{{
                            gateway.webhook_url
                        }}</code>
                        <button
                            type="button"
                            class="shrink-0 text-[#005bd3] hover:underline dark:text-[#7cb8ff]"
                            @click="copyWebhook(gateway)"
                        >
                            {{ copied === gateway.id ? 'Copied' : 'Copy' }}
                        </button>
                    </p>
                    <p
                        v-if="gateway.connection_error"
                        class="text-xs text-[#e51c00]"
                    >
                        {{ gateway.connection_error }}
                    </p>
                </div>
                <div class="flex shrink-0 gap-1.5">
                    <PButton size="slim" @click="openGateway(gateway)"
                        >Keys</PButton
                    >
                    <PButton
                        size="slim"
                        :disabled="!gateway.is_complete"
                        @click="testGateway(gateway)"
                        >Test</PButton
                    >
                    <PButton
                        size="slim"
                        :variant="gateway.is_active ? 'secondary' : 'primary'"
                        :disabled="!gateway.is_active && !gateway.is_complete"
                        @click="toggleGateway(gateway)"
                    >
                        {{ gateway.is_active ? 'Turn off' : 'Turn on' }}
                    </PButton>
                </div>
            </li>
        </ul>
    </PCard>

    <PCard
        v-if="unlisted.length"
        title="Not in your list"
        subtitle="Orders use these values, but they are not configured as methods"
        class="mb-4"
    >
        <div class="flex flex-wrap gap-1.5">
            <PBadge v-for="name in unlisted" :key="name" tone="warning">
                {{ name }}
            </PBadge>
        </div>
    </PCard>

    <PCard :padding="false">
        <PTable
            v-if="methods.length"
            :headers="['Method', 'Status', 'Orders', 'Revenue', 'Order', '']"
            :align-right="[2, 3, 4, 5]"
        >
            <tr
                v-for="method in methods"
                :key="method.id"
                class="border-b border-[#f0f0f0] last:border-0 dark:border-[#2a2a2a]"
            >
                <td class="px-4 py-2.5">
                    <p
                        class="text-[13px] font-medium text-[#303030] dark:text-[#e3e3e3]"
                    >
                        <span class="mr-1">{{ method.glyph }}</span>
                        {{ method.name }}
                    </p>
                    <p v-if="method.description" class="text-xs text-[#8a8a8a]">
                        {{ method.description }}
                    </p>
                </td>
                <td class="px-4 py-2.5 text-right">
                    <PBadge :tone="method.is_active ? 'success' : 'neutral'">
                        {{ method.is_active ? 'Active' : 'Hidden' }}
                    </PBadge>
                </td>
                <td class="px-4 py-2.5 text-right text-[13px] tabular-nums">
                    {{ number(method.orders_count) }}
                </td>
                <td class="px-4 py-2.5 text-right text-[13px] tabular-nums">
                    {{ currency(method.revenue) }}
                </td>
                <td
                    class="px-4 py-2.5 text-right text-[13px] text-[#8a8a8a] tabular-nums"
                >
                    {{ method.position }}
                </td>
                <td class="px-4 py-2.5">
                    <div class="flex justify-end gap-1.5">
                        <PButton size="slim" @click="open(method)">
                            Edit
                        </PButton>
                        <PButton size="slim" @click="toggle(method)">
                            {{ method.is_active ? 'Hide' : 'Activate' }}
                        </PButton>
                        <PButton
                            size="slim"
                            variant="critical"
                            :disabled="method.orders_count > 0"
                            @click="destroy(method)"
                        >
                            Delete
                        </PButton>
                    </div>
                </td>
            </tr>
        </PTable>

        <PEmptyState
            v-else
            title="No payment methods"
            description="Add the ways your buyers pay so staff can pick one on an order."
        />
    </PCard>

    <PModal
        :open="show"
        :title="editing ? 'Edit payment method' : 'Add payment method'"
        size="small"
        @close="show = false"
    >
        <div class="space-y-3">
            <PTextField
                v-model="form.name"
                label="Name"
                required
                placeholder="UPI, Cash on Delivery…"
                :error="form.errors.name"
                help-text="Shown on orders. Renaming updates existing orders too."
            />
            <PTextarea
                v-model="form.description"
                label="Description"
                :rows="2"
                :error="form.errors.description"
                placeholder="Anything staff should know about this method"
            />
            <PTextField
                v-model="form.icon"
                label="Icon"
                placeholder="⚡"
                :error="form.errors.icon"
                help-text="One emoji, drawn beside this method in the shopper app. Leave blank to derive one."
            />
            <PTextField
                v-model="form.position"
                label="Sort order"
                type="number"
                min="0"
                :error="form.errors.position"
                help-text="Lower numbers appear first."
            />
            <PCheckbox
                v-model="form.is_active"
                label="Available for new orders"
                help-text="Hidden methods stay on past orders but cannot be picked."
            />
        </div>

        <template #footer>
            <PButton @click="show = false">Cancel</PButton>
            <PButton
                variant="primary"
                :loading="form.processing"
                @click="submit"
            >
                {{ editing ? 'Save' : 'Add method' }}
            </PButton>
        </template>
    </PModal>

    <PModal
        :open="showGateway"
        :title="editingGateway ? `${editingGateway.name} keys` : 'Gateway keys'"
        size="small"
        @close="showGateway = false"
    >
        <div v-if="editingGateway && gatewayDriver" class="space-y-3">
            <p class="text-xs text-[#8a8a8a]">
                Find these in {{ gatewayDriver.docs }}.
            </p>

            <PSelect
                v-if="gatewayDriver.has_modes"
                v-model="gatewayForm.mode"
                label="Mode"
                :options="[
                    { value: 'test', label: 'Test (sandbox) — no real money' },
                    { value: 'live', label: 'Live — real payments' },
                ]"
                :error="gatewayForm.errors.mode"
                help-text="Use the keys that belong to this mode. Sandbox keys do not work in Live."
            />
            <p v-else class="text-xs text-[#8a8a8a]">
                Test or live is decided by the key itself (rzp_test_… or
                rzp_live_…).
            </p>

            <div
                class="space-y-3 rounded-lg bg-[#f7f7f7] p-3 dark:bg-[#282828]"
            >
                <PTextField
                    v-for="(field, key) in gatewayDriver.fields"
                    :key="key"
                    v-model="gatewayForm.credentials[key]"
                    :label="field.label"
                    :autocomplete="field.secret ? 'new-password' : 'off'"
                    :required="field.required && !gatewayFieldSet(key)"
                    :type="field.secret ? 'password' : 'text'"
                    :placeholder="
                        gatewayFieldSet(key)
                            ? '•••••••• saved (leave blank to keep)'
                            : ''
                    "
                    :error="gatewayForm.errors[`credentials.${key}`]"
                    :help-text="field.help"
                />
                <p class="text-xs text-[#8a8a8a]">
                    Stored encrypted. Secrets never leave the server; only the
                    publishable key is sent to the app. Save, then press Test —
                    testing charges nothing.
                </p>
            </div>

            <div class="text-xs text-[#8a8a8a]">
                <p class="mb-1 font-medium text-[#303030] dark:text-[#e3e3e3]">
                    Webhook URL
                </p>
                <code class="block break-all select-all">{{
                    editingGateway.webhook_url
                }}</code>
                <p class="mt-1">
                    Add this in the gateway's dashboard so a payment is saved
                    even when the app closes before reporting back.
                </p>
            </div>
        </div>

        <template #footer>
            <PButton @click="showGateway = false">Cancel</PButton>
            <PButton
                variant="primary"
                :loading="gatewayForm.processing"
                @click="submitGateway"
            >
                Save keys
            </PButton>
        </template>
    </PModal>
</template>

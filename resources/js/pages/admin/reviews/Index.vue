<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import MetricCard from '@/components/admin/MetricCard.vue';
import PageHeader from '@/components/admin/PageHeader.vue';
import PBadge from '@/components/admin/PBadge.vue';
import PButton from '@/components/admin/PButton.vue';
import PCard from '@/components/admin/PCard.vue';
import PEmptyState from '@/components/admin/PEmptyState.vue';
import PPagination from '@/components/admin/PPagination.vue';
import PSelect from '@/components/admin/PSelect.vue';
import PTextField from '@/components/admin/PTextField.vue';
import { date, number } from '@/lib/format';

type Report = {
    id: number;
    reason: string;
    reason_label: string;
    details: string | null;
    status: 'open' | 'resolved' | 'dismissed';
    reporter: string;
    resolved_by: string | null;
    resolved_at: string | null;
    created_at: string | null;
};

type Review = {
    id: number;
    rating: number;
    title: string | null;
    body: string | null;
    status: string;
    is_verified: boolean;
    created_at: string | null;
    product: { id: number; name: string } | null;
    author: {
        id: number;
        name: string;
        email: string | null;
        closed: boolean;
    } | null;
    open_reports_count: number;
    reports: Report[];
};

const props = defineProps<{
    reviews: {
        data: Review[];
        links: { url: string | null; label: string; active: boolean }[];
        from: number | null;
        to: number | null;
        total: number;
    };
    filters: {
        view: 'reported' | 'hidden' | 'all';
        search?: string;
        rating?: number | string;
    };
    summary: {
        reported: number;
        open_reports: number;
        hidden: number;
        published: number;
    };
}>();

const search = ref(props.filters.search ?? '');
const rating = ref(String(props.filters.rating ?? ''));

const go = (view = props.filters.view) =>
    router.get(
        '/admin/reviews',
        {
            view,
            search: search.value || undefined,
            rating: rating.value || undefined,
        },
        { preserveState: true, replace: true },
    );

let timer: ReturnType<typeof setTimeout> | undefined;

watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(() => go(), 350);
});

watch(rating, () => go());

const busy = ref<number | null>(null);

const act = (review: Review, action: 'hide' | 'restore' | 'dismiss') =>
    router.patch(
        `/admin/reviews/${review.id}/${action}`,
        {},
        {
            preserveScroll: true,
            onStart: () => (busy.value = review.id),
            onFinish: () => (busy.value = null),
        },
    );

const views = [
    { value: 'reported', label: 'Reported' },
    { value: 'hidden', label: 'Removed' },
    { value: 'all', label: 'All reviews' },
] as const;

const reportTone = (status: Report['status']) =>
    status === 'open'
        ? 'attention'
        : status === 'resolved'
          ? 'success'
          : 'neutral';

const stars = (n: number) => '★'.repeat(n) + '☆'.repeat(5 - n);
</script>

<template>
    <Head title="Reviews" />

    <PageHeader
        title="Reviews"
        subtitle="What shoppers reported from the app. Remove takes a review down for everyone but its author; restore puts it back."
    />

    <div class="mb-4 grid gap-3 sm:grid-cols-4">
        <MetricCard
            label="Reviews reported"
            :value="number(summary.reported)"
            caption="waiting on a decision"
        />
        <MetricCard
            label="Open reports"
            :value="number(summary.open_reports)"
        />
        <MetricCard label="Removed" :value="number(summary.hidden)" />
        <MetricCard label="Published" :value="number(summary.published)" />
    </div>

    <PCard class="mb-4">
        <div class="mb-3 flex flex-wrap gap-2">
            <button
                v-for="v in views"
                :key="v.value"
                type="button"
                class="rounded-lg px-3 py-1.5 text-[13px] font-medium"
                :class="
                    filters.view === v.value
                        ? 'bg-[#303030] text-white dark:bg-[#e3e3e3] dark:text-[#1a1a1a]'
                        : 'bg-[#f1f1f1] text-[#303030] hover:bg-[#e3e3e3] dark:bg-[#2a2a2a] dark:text-[#e3e3e3] dark:hover:bg-[#333]'
                "
                @click="go(v.value)"
            >
                {{ v.label }}
                <template v-if="v.value === 'reported' && summary.reported">
                    · {{ number(summary.reported) }}
                </template>
            </button>
        </div>
        <div class="grid gap-3 sm:grid-cols-3">
            <PTextField
                v-model="search"
                label="Search"
                placeholder="Product or review text"
            />
            <PSelect
                v-model="rating"
                label="Rating"
                :options="[
                    { value: '', label: 'Any rating' },
                    ...[5, 4, 3, 2, 1].map((n) => ({
                        value: String(n),
                        label: `${n} star${n === 1 ? '' : 's'}`,
                    })),
                ]"
            />
        </div>
    </PCard>

    <div v-if="reviews.data.length" class="space-y-3">
        <PCard v-for="review in reviews.data" :key="review.id">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0 flex-1">
                    <p class="text-xs text-[#8a8a8a]">
                        {{ review.product?.name ?? 'Deleted product' }}
                    </p>
                    <p class="mt-0.5 flex flex-wrap items-center gap-2">
                        <span
                            class="text-[15px] tracking-wider text-[#b98900]"
                            :aria-label="`${review.rating} out of 5`"
                        >
                            {{ stars(review.rating) }}
                        </span>
                        <PBadge
                            v-if="review.status === 'hidden'"
                            tone="critical"
                            >Removed</PBadge
                        >
                        <PBadge
                            v-else-if="review.status === 'published'"
                            tone="success"
                            >Published</PBadge
                        >
                        <PBadge v-else>{{ review.status }}</PBadge>
                        <PBadge
                            v-if="review.open_reports_count"
                            tone="attention"
                        >
                            {{ review.open_reports_count }} open report{{
                                review.open_reports_count === 1 ? '' : 's'
                            }}
                        </PBadge>
                    </p>
                    <p
                        v-if="review.title"
                        class="mt-1.5 text-[13px] font-semibold text-[#303030] dark:text-[#e3e3e3]"
                    >
                        {{ review.title }}
                    </p>
                    <p
                        v-if="review.body"
                        class="mt-1 text-[13px] whitespace-pre-line text-[#303030] dark:text-[#e3e3e3]"
                    >
                        {{ review.body }}
                    </p>
                    <p
                        v-if="!review.title && !review.body"
                        class="mt-1 text-[13px] text-[#8a8a8a] italic"
                    >
                        Stars only, no text.
                    </p>
                    <p class="mt-1.5 text-xs text-[#8a8a8a]">
                        By
                        <a
                            v-if="review.author && !review.author.closed"
                            :href="`/admin/customers/${review.author.id}`"
                            class="underline hover:text-[#303030] dark:hover:text-[#e3e3e3]"
                            >{{ review.author.name }}</a
                        >
                        <template v-else-if="review.author"
                            >{{ review.author.name }} (account closed)</template
                        >
                        <template v-else>an unknown shopper</template>
                        · {{ date(review.created_at) }}
                    </p>
                </div>

                <div class="flex shrink-0 flex-wrap gap-2">
                    <template v-if="review.status === 'hidden'">
                        <PButton
                            size="slim"
                            :loading="busy === review.id"
                            @click="act(review, 'restore')"
                        >
                            Restore
                        </PButton>
                    </template>
                    <template v-else>
                        <PButton
                            v-if="review.open_reports_count"
                            size="slim"
                            :disabled="busy === review.id"
                            @click="act(review, 'dismiss')"
                        >
                            Keep it up
                        </PButton>
                        <PButton
                            size="slim"
                            variant="critical"
                            :loading="busy === review.id"
                            @click="act(review, 'hide')"
                        >
                            Remove review
                        </PButton>
                    </template>
                </div>
            </div>

            <div
                v-if="review.reports.length"
                class="mt-3 space-y-2 border-t border-[#f0f0f0] pt-3 dark:border-[#2a2a2a]"
            >
                <p
                    class="text-xs font-semibold tracking-wide text-[#616161] uppercase dark:text-[#b5b5b5]"
                >
                    Reports
                </p>
                <div
                    v-for="report in review.reports"
                    :key="report.id"
                    class="rounded-lg bg-[#fafafa] px-3 py-2 dark:bg-[#232323]"
                >
                    <p class="flex flex-wrap items-center gap-2 text-[13px]">
                        <span
                            class="font-medium text-[#303030] dark:text-[#e3e3e3]"
                            >{{ report.reason_label }}</span
                        >
                        <PBadge :tone="reportTone(report.status)">{{
                            report.status
                        }}</PBadge>
                    </p>
                    <p
                        v-if="report.details"
                        class="mt-1 text-[13px] whitespace-pre-line text-[#303030] dark:text-[#e3e3e3]"
                    >
                        “{{ report.details }}”
                    </p>
                    <p class="mt-1 text-xs text-[#8a8a8a]">
                        {{ report.reporter }} · {{ date(report.created_at) }}
                        <template v-if="report.resolved_by">
                            ·
                            {{
                                report.status === 'resolved'
                                    ? 'removed'
                                    : 'dismissed'
                            }}
                            by
                            {{ report.resolved_by }}
                        </template>
                    </p>
                </div>
            </div>
        </PCard>
    </div>

    <PCard v-else :padding="false">
        <PEmptyState
            :title="
                filters.view === 'reported'
                    ? 'Nothing reported'
                    : 'No reviews here'
            "
            :description="
                filters.view === 'reported'
                    ? 'When a shopper reports a review from the app, it lands here.'
                    : 'No review matches these filters.'
            "
        />
    </PCard>

    <PPagination
        v-if="reviews.total > 20"
        class="mt-3"
        :links="reviews.links"
        :from="reviews.from"
        :to="reviews.to"
        :total="reviews.total"
    />
</template>

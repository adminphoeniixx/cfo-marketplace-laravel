<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

defineProps<{
    store: {
        name: string;
        email: string | null;
        phone: string | null;
        hours: string | null;
    };
    faq: { id: number; question: string; answer: string }[];
    legal: { slug: string; title: string }[];
}>();
</script>

<template>
    <Head>
        <title>{{ `Support — ${store.name}` }}</title>
        <meta
            name="description"
            :content="`Contact ${store.name} support and find answers to common questions about orders, delivery and your account.`"
        />
    </Head>

    <div
        class="min-h-screen bg-[#f7f7f7] text-[#303030] dark:bg-[#1a1a1a] dark:text-[#e3e3e3]"
    >
        <header
            class="sticky top-0 z-10 border-b border-[#e3e3e3] bg-white/85 backdrop-blur dark:border-[#2a2a2a] dark:bg-[#1a1a1a]/85"
        >
            <div
                class="mx-auto flex max-w-3xl items-center justify-between gap-4 px-5 py-3.5"
            >
                <a
                    href="/"
                    class="text-[13px] font-semibold hover:text-[#00795c] dark:hover:text-[#4fd1ab]"
                >
                    {{ store.name }}
                </a>
                <span
                    class="rounded-full bg-[#f0f0f0] px-2.5 py-1 text-xs font-medium text-[#616161] dark:bg-[#2a2a2a] dark:text-[#b5b5b5]"
                    >Support</span
                >
            </div>
        </header>

        <main class="mx-auto max-w-3xl px-5 pb-16">
            <div
                class="border-b border-[#e3e3e3] py-10 sm:py-14 dark:border-[#2a2a2a]"
            >
                <p
                    class="text-xs font-medium tracking-wide text-[#8a8a8a] uppercase"
                >
                    {{ store.name }}
                </p>
                <h1
                    class="mt-2 text-3xl font-semibold tracking-tight text-balance sm:text-4xl"
                >
                    How can we help?
                </h1>
                <p
                    class="mt-4 max-w-xl text-[15px] leading-relaxed text-[#616161] dark:text-[#b5b5b5]"
                >
                    Questions about an order, a delivery, a refund or your
                    account — get in touch and we will sort it out. Signed in to
                    the app, you can also raise a ticket under Account, then
                    Help.
                </p>
            </div>

            <section class="py-10">
                <h2 class="text-lg font-semibold tracking-tight">Contact us</h2>
                <div class="mt-5 grid gap-4 sm:grid-cols-2">
                    <a
                        v-if="store.email"
                        :href="`mailto:${store.email}`"
                        class="rounded-xl border border-[#e3e3e3] bg-white px-5 py-5 hover:border-[#00a47c] dark:border-[#2a2a2a] dark:bg-[#232323] dark:hover:border-[#4fd1ab]"
                    >
                        <p
                            class="text-xs font-medium tracking-wide text-[#8a8a8a] uppercase"
                        >
                            Email
                        </p>
                        <p
                            class="mt-1.5 text-[15px] font-medium break-all text-[#00795c] dark:text-[#4fd1ab]"
                        >
                            {{ store.email }}
                        </p>
                    </a>
                    <a
                        v-if="store.phone"
                        :href="`tel:${store.phone.replace(/\s+/g, '')}`"
                        class="rounded-xl border border-[#e3e3e3] bg-white px-5 py-5 hover:border-[#00a47c] dark:border-[#2a2a2a] dark:bg-[#232323] dark:hover:border-[#4fd1ab]"
                    >
                        <p
                            class="text-xs font-medium tracking-wide text-[#8a8a8a] uppercase"
                        >
                            Phone
                        </p>
                        <p
                            class="mt-1.5 text-[15px] font-medium text-[#00795c] dark:text-[#4fd1ab]"
                        >
                            {{ store.phone }}
                        </p>
                    </a>
                </div>
                <p
                    v-if="store.hours"
                    class="mt-4 text-[13px] text-[#616161] dark:text-[#b5b5b5]"
                >
                    {{ store.hours }}
                </p>
            </section>

            <section
                v-if="faq.length"
                class="border-t border-[#e3e3e3] py-10 dark:border-[#2a2a2a]"
            >
                <h2 class="text-lg font-semibold tracking-tight">
                    Common questions
                </h2>
                <div class="mt-5 space-y-3">
                    <details
                        v-for="item in faq"
                        :key="item.id"
                        class="group rounded-xl border border-[#e3e3e3] bg-white px-5 py-4 dark:border-[#2a2a2a] dark:bg-[#232323]"
                    >
                        <summary
                            class="flex cursor-pointer list-none items-center justify-between gap-4 text-[15px] font-medium"
                        >
                            {{ item.question }}
                            <span
                                class="shrink-0 text-[#8a8a8a] transition-transform group-open:rotate-45"
                                aria-hidden="true"
                                >+</span
                            >
                        </summary>
                        <p
                            class="mt-3 text-[14px] leading-relaxed whitespace-pre-line text-[#474747] dark:text-[#b5b5b5]"
                        >
                            {{ item.answer }}
                        </p>
                    </details>
                </div>
            </section>

            <footer
                class="border-t border-[#e3e3e3] pt-8 text-sm text-[#616161] dark:border-[#2a2a2a] dark:text-[#b5b5b5]"
            >
                <ul class="flex flex-wrap gap-2">
                    <li v-for="page in legal" :key="page.slug">
                        <a
                            :href="`/legal/${page.slug}`"
                            class="inline-block rounded-full border border-[#e3e3e3] bg-white px-3 py-1.5 text-[13px] hover:border-[#00a47c] hover:text-[#00795c] dark:border-[#2a2a2a] dark:bg-[#232323] dark:hover:border-[#4fd1ab] dark:hover:text-[#4fd1ab]"
                            >{{ page.title }}</a
                        >
                    </li>
                    <li>
                        <a
                            href="/account/delete"
                            class="inline-block rounded-full border border-[#e3e3e3] bg-white px-3 py-1.5 text-[13px] hover:border-[#00a47c] hover:text-[#00795c] dark:border-[#2a2a2a] dark:bg-[#232323] dark:hover:border-[#4fd1ab] dark:hover:text-[#4fd1ab]"
                            >Delete your account</a
                        >
                    </li>
                </ul>
            </footer>
        </main>
    </div>
</template>

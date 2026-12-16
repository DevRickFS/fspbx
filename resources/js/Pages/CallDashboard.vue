<template>
    <MainLayout>
        <Notification
            :show="notificationShow"
            :type="notificationType"
            :messages="notificationMessages"
            @update:show="hideNotification"
        />

        <main class="bg-slate-50/60">
            <div class="mx-auto max-w-none px-4 py-8 sm:px-6 lg:px-8">
                <div class="mb-6">
                    <p class="text-sm font-medium text-cyan-700">{{ $t('Status') }}</p>
                    <h1 class="mt-1 text-2xl font-semibold tracking-tight text-gray-950 sm:text-3xl">
                        {{ $t('Call Dashboard') }}
                    </h1>
                </div>

                <section class="mb-6 rounded-lg bg-white p-5 shadow-sm ring-1 ring-gray-200">
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
                        <div class="min-w-0">
                            <label class="mb-1 block text-xs font-medium text-gray-600">{{ $t('Date range') }}</label>
                            <div class="min-w-0">
                                <DatePicker
                                    :dateRange="filterData.dateRange"
                                    :timezone="timezone"
                                    :format="datePickerFormat"
                                    :clearable="false"
                                    @update:date-range="handleUpdateDateRange"
                                />
                            </div>
                        </div>

                        <div class="min-w-0">
                            <label class="mb-1 block text-xs font-medium text-gray-600">{{ $t('Direction') }}</label>
                            <multiselect
                                v-model="filterData.direction"
                                :options="directionOptions"
                                :searchable="false"
                                :close-on-select="true"
                                :show-labels="false"
                                :allow-empty="true"
                                track-by="value"
                                label="name"
                                :placeholder="$t('All directions')"
                                :aria-label="$t('Filter by call direction')"
                            ></multiselect>
                        </div>

                        <div class="min-w-0">
                            <label class="mb-1 block text-xs font-medium text-gray-600">{{ $t('Queue') }}</label>
                            <multiselect
                                v-model="filterData.call_center_queue_uuid"
                                :options="options.queues"
                                :searchable="true"
                                :close-on-select="true"
                                :show-labels="false"
                                :allow-empty="true"
                                track-by="value"
                                label="label"
                                :placeholder="$t('All queues')"
                                :aria-label="$t('Filter by queue')"
                            ></multiselect>
                        </div>

                        <div class="min-w-0">
                            <label class="mb-1 block text-xs font-medium text-gray-600">{{ $t('Ring group') }}</label>
                            <multiselect
                                v-model="filterData.ring_group_uuid"
                                :options="options.ring_groups"
                                :searchable="true"
                                :close-on-select="true"
                                :show-labels="false"
                                :allow-empty="true"
                                track-by="value"
                                label="label"
                                :placeholder="$t('All ring groups')"
                                :aria-label="$t('Filter by ring group')"
                            ></multiselect>
                        </div>

                        <div class="min-w-0">
                            <label class="mb-1 block text-xs font-medium text-gray-600">{{ $t('Extension') }}</label>
                            <multiselect
                                v-model="filterData.extension_uuid"
                                :options="options.extensions"
                                :searchable="true"
                                :close-on-select="true"
                                :show-labels="false"
                                :allow-empty="true"
                                track-by="value"
                                label="label"
                                :placeholder="$t('All extensions')"
                                :aria-label="$t('Filter by extension')"
                            ></multiselect>
                        </div>

                        <div class="min-w-0">
                            <label class="mb-1 block text-xs font-medium text-gray-600">{{ $t('Result') }}</label>
                            <multiselect
                                v-model="filterData.result"
                                :options="resultOptions"
                                :searchable="false"
                                :close-on-select="true"
                                :show-labels="false"
                                :allow-empty="true"
                                track-by="value"
                                label="name"
                                :placeholder="$t('All results')"
                                :aria-label="$t('Filter by call result')"
                            ></multiselect>
                        </div>
                    </div>

                    <div class="mt-4 flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            :disabled="loading"
                            @click="fetchData"
                            class="inline-flex items-center justify-center rounded-md bg-indigo-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            {{ $t('Search') }}
                        </button>
                        <button
                            type="button"
                            :disabled="loading"
                            @click="handleFiltersReset"
                            class="inline-flex items-center justify-center rounded-md bg-white px-3 py-2 text-sm font-semibold text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            {{ $t('Clear') }}
                        </button>
                    </div>
                </section>

                <section class="mb-6">
                    <h2 class="mb-3 flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-gray-500">
                        <ChartBarIcon class="h-4 w-4" aria-hidden="true" />
                        <span>{{ $t('Performance') }}</span>
                    </h2>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <div
                            v-for="card in performanceCards"
                            :key="card.key"
                            class="flex h-full min-w-0 flex-col rounded-lg bg-white p-5 shadow-sm ring-1 ring-gray-200"
                        >
                            <PanelHeader
                                as="p"
                                :icon="card.icon"
                                :title="card.title"
                                :color="card.color"
                                :background="card.background"
                            />
                            <template v-if="loading">
                                <div class="mt-4 h-8 w-24 animate-pulse rounded bg-gray-100"></div>
                                <div class="mt-3 space-y-2">
                                    <div class="h-3 w-32 animate-pulse rounded bg-gray-100"></div>
                                    <div class="h-3 w-24 animate-pulse rounded bg-gray-100"></div>
                                </div>
                            </template>
                            <template v-else>
                                <p class="mt-4 text-3xl font-bold leading-none tabular-nums" :style="{ color: card.color }">{{ card.value }}</p>
                                <div v-if="card.lines.length" class="mt-3 space-y-0.5 text-xs text-gray-500">
                                    <p v-for="(line, index) in card.lines" :key="index">{{ line }}</p>
                                </div>
                            </template>
                        </div>
                    </div>
                </section>

                <section class="mb-6">
                    <h2 class="mb-3 flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-gray-500">
                        <ChartPieIcon class="h-4 w-4" aria-hidden="true" />
                        <span>{{ $t('Results') }}</span>
                    </h2>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div
                            v-for="card in resultCards"
                            :key="card.key"
                            class="flex h-full min-w-0 flex-col rounded-lg bg-white p-5 shadow-sm ring-1 ring-gray-200"
                        >
                            <PanelHeader
                                as="p"
                                :icon="card.icon"
                                :title="card.title"
                                :color="card.color"
                                :background="card.background"
                            />
                            <template v-if="loading">
                                <div class="mt-4 h-8 w-20 animate-pulse rounded bg-gray-100"></div>
                                <div class="mt-3 space-y-2">
                                    <div class="h-3 w-24 animate-pulse rounded bg-gray-100"></div>
                                    <div class="h-3 w-16 animate-pulse rounded bg-gray-100"></div>
                                </div>
                            </template>
                            <template v-else>
                                <p class="mt-4 text-3xl font-bold leading-none tabular-nums" :style="{ color: card.color }">{{ card.value }}</p>
                                <div v-if="card.lines.length" class="mt-3 space-y-0.5 text-xs text-gray-500">
                                    <p v-for="(line, index) in card.lines" :key="index">{{ line }}</p>
                                </div>
                            </template>
                        </div>
                    </div>
                </section>

                <section class="mb-6 rounded-lg bg-white p-5 shadow-sm ring-1 ring-gray-200">
                    <PanelHeader
                        class="mb-4"
                        :icon="ChartBarIcon"
                        :title="$t('Calls over time')"
                        color="#047857"
                        background="#d1fae5"
                    >
                        <span v-if="loaded && period" class="text-xs text-gray-500">{{ periodLabel }}</span>
                    </PanelHeader>
                    <div v-if="loading" class="flex h-72 items-center justify-center text-sm text-gray-500">
                        {{ $t('Loading...') }}
                    </div>
                    <div v-else-if="!hasCalls" class="flex h-72 items-center justify-center text-sm text-gray-500">
                        {{ $t('No calls found for this period.') }}
                    </div>
                    <template v-else>
                        <div class="mb-4">
                            <p class="text-3xl font-bold leading-none tabular-nums" style="color: #047857">{{ formatNumber(timelineSummary.total) }}</p>
                            <div class="mt-3 space-y-0.5 text-xs text-gray-500">
                                <p>{{ timelineSummary.averageLine }}</p>
                                <p v-if="timelineSummary.peakLine">{{ timelineSummary.peakLine }}</p>
                            </div>
                        </div>
                        <div class="h-72">
                            <Bar :data="timelineChartData" :options="timelineChartOptions" />
                        </div>
                    </template>
                </section>

                <div class="mb-6 grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <section class="rounded-lg bg-white p-5 shadow-sm ring-1 ring-gray-200">
                        <PanelHeader
                            class="mb-4"
                            :icon="ArrowsRightLeftIcon"
                            :title="$t('By direction')"
                            color="#0369a1"
                            background="#e0f2fe"
                        />
                        <div v-if="loading" class="flex h-64 items-center justify-center text-sm text-gray-500">
                            {{ $t('Loading...') }}
                        </div>
                        <div v-else-if="!hasCalls" class="flex h-64 items-center justify-center text-sm text-gray-500">
                            {{ $t('No calls found for this period.') }}
                        </div>
                        <div v-else class="flex flex-col items-center gap-6 sm:flex-row">
                            <div class="relative mx-auto h-64 w-full max-w-xs sm:mx-0">
                                <Doughnut :data="directionChartData" :options="doughnutChartOptions" />
                                <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
                                    <p class="text-3xl font-bold leading-none tabular-nums text-gray-900">{{ formatNumber(directionTotal) }}</p>
                                    <p class="mt-1 text-xs text-gray-500">{{ $t('calls') }}</p>
                                </div>
                            </div>
                            <ul class="w-full space-y-2 sm:flex-1">
                                <li v-for="row in directionRows" :key="row.key" class="flex items-center gap-2 text-sm">
                                    <span class="h-2.5 w-2.5 shrink-0 rounded-[3px]" :style="{ backgroundColor: DIRECTION_COLORS[row.key] ?? '#9ca3af' }"></span>
                                    <span class="min-w-0 flex-1 truncate text-gray-700">{{ directionLabel(row.key) }}</span>
                                    <span class="tabular-nums font-semibold text-gray-900">{{ formatNumber(row.total) }}</span>
                                    <span class="w-14 text-right tabular-nums text-gray-500">{{ formatPercent(row.percent) }}</span>
                                </li>
                            </ul>
                        </div>
                    </section>

                    <section class="rounded-lg bg-white p-5 shadow-sm ring-1 ring-gray-200">
                        <PanelHeader
                            class="mb-4"
                            :icon="ChartPieIcon"
                            :title="$t('By result')"
                            color="#4338ca"
                            background="#e0e7ff"
                        />
                        <div v-if="loading" class="flex h-64 items-center justify-center text-sm text-gray-500">
                            {{ $t('Loading...') }}
                        </div>
                        <div v-else-if="!hasCalls" class="flex h-64 items-center justify-center text-sm text-gray-500">
                            {{ $t('No calls found for this period.') }}
                        </div>
                        <div v-else class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-100 text-sm">
                                <thead class="bg-gray-50">
                                    <tr class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                                        <th class="px-3 py-2">{{ $t('Result') }}</th>
                                        <th class="px-3 py-2 text-right">{{ $t('Total') }}</th>
                                        <th class="px-3 py-2 text-right">%</th>
                                        <th class="px-3 py-2 text-right">{{ $t('Minutes') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <tr v-for="row in results" :key="row.key" class="hover:bg-gray-50">
                                        <td class="px-3 py-2 text-gray-900">
                                            <span class="mr-2 inline-block h-2.5 w-2.5 rounded-[3px]" :style="{ backgroundColor: RESULT_COLORS[row.key] ?? '#9ca3af' }"></span>
                                            {{ resultLabel(row.key) }}
                                        </td>
                                        <td class="px-3 py-2 text-right tabular-nums text-gray-900">{{ formatNumber(row.total) }}</td>
                                        <td class="px-3 py-2 text-right tabular-nums text-gray-500">{{ formatPercent(row.percent) }}</td>
                                        <td class="px-3 py-2 text-right tabular-nums text-gray-500">{{ formatMinutes(row.minutes) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>

                <section class="mb-6 rounded-lg bg-white p-5 shadow-sm ring-1 ring-gray-200">
                    <PanelHeader
                        class="mb-4"
                        :icon="ExclamationTriangleIcon"
                        :title="$t('Other / review - by reason')"
                        color="#b45309"
                        background="#fef3c7"
                    />
                    <div v-if="loading" class="flex h-32 items-center justify-center text-sm text-gray-500">
                        {{ $t('Loading...') }}
                    </div>
                    <div v-else-if="otherReasons.length === 0" class="flex h-32 items-center justify-center text-sm text-gray-500">
                        {{ $t('No calls in Other / review for this period.') }}
                    </div>
                    <div v-else class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-100 text-sm">
                            <thead class="bg-gray-50">
                                <tr class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                                    <th class="px-3 py-2">{{ $t('Reason') }}</th>
                                    <th class="px-3 py-2 text-right">{{ $t('Total') }}</th>
                                    <th class="px-3 py-2 text-right">{{ $t('% of other') }}</th>
                                    <th class="px-3 py-2 text-right">{{ $t('Minutes') }}</th>
                                    <th class="px-3 py-2">{{ $t('Top destinations') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="row in otherReasons" :key="row.key" class="hover:bg-gray-50">
                                    <td class="px-3 py-2 text-gray-900">{{ otherReasonLabel(row.key) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums text-gray-900">{{ formatNumber(row.total) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums text-gray-500">{{ formatPercent(row.percent) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums text-gray-500">{{ formatMinutes(row.minutes) }}</td>
                                    <td class="px-3 py-2 text-gray-600">
                                        <span v-for="(destination, index) in row.destinations" :key="destination.label">
                                            <span v-if="index > 0">, </span>{{ destination.label }} ({{ formatNumber(destination.total) }})
                                        </span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <div class="grid grid-cols-1 gap-4 xl:grid-cols-3">
                    <section
                        v-for="section in rankingSections"
                        :key="section.key"
                        class="rounded-lg bg-white p-5 shadow-sm ring-1 ring-gray-200"
                    >
                        <PanelHeader
                            class="mb-4"
                            :icon="section.icon"
                            :title="section.title"
                            :color="section.color"
                            :background="section.background"
                        />
                        <div v-if="loading" class="py-8 text-center text-sm text-gray-500">
                            {{ $t('Loading...') }}
                        </div>
                        <div v-else-if="section.rows.length === 0" class="py-8 text-center text-sm text-gray-500">
                            {{ $t('No calls found for this period.') }}
                        </div>
                        <div v-else class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-100 text-sm">
                                <thead class="bg-gray-50">
                                    <tr class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                                        <th class="px-3 py-2">{{ $t('Name') }}</th>
                                        <th class="px-3 py-2 text-right">{{ $t('Total') }}</th>
                                        <th class="px-3 py-2 text-right">{{ $t('Answered calls') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <tr v-for="row in section.rows" :key="row.uuid" class="hover:bg-gray-50">
                                        <td class="max-w-xs truncate px-3 py-2 text-gray-900" :title="row.label">{{ row.label }}</td>
                                        <td class="px-3 py-2 text-right tabular-nums text-gray-900">{{ formatNumber(row.total) }}</td>
                                        <td class="px-3 py-2 text-right tabular-nums text-gray-500">{{ formatNumber(row.answered) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>

                <section class="mt-6 rounded-lg bg-white p-5 shadow-sm ring-1 ring-gray-200">
                    <PanelHeader
                        class="mb-4"
                        :icon="WrenchScrewdriverIcon"
                        :title="$t('Technical status (FS PBX)')"
                        color="#374151"
                        background="#e5e7eb"
                    />
                    <div v-if="loading" class="text-sm text-gray-500">{{ $t('Loading...') }}</div>
                    <div v-else-if="statuses.length === 0" class="text-sm text-gray-500">
                        {{ $t('No calls found for this period.') }}
                    </div>
                    <ul v-else class="grid grid-cols-1 gap-x-6 gap-y-1 text-sm sm:grid-cols-2 lg:grid-cols-3">
                        <li v-for="row in statuses" :key="row.key" class="flex items-center justify-between border-b border-gray-100 py-1">
                            <span class="text-gray-600">{{ statusLabel(row.key) }}</span>
                            <span class="font-medium tabular-nums text-gray-900">{{ formatNumber(row.total) }}</span>
                        </li>
                    </ul>
                </section>
            </div>
        </main>
    </MainLayout>
</template>

<script setup>
import { computed, defineComponent, h, onMounted, ref } from 'vue';
import axios from 'axios';
import moment from 'moment-timezone';
import Multiselect from 'vue-multiselect';
import 'vue-multiselect/dist/vue-multiselect.css';
import { Bar, Doughnut } from 'vue-chartjs';
import {
    ArcElement,
    BarElement,
    CategoryScale,
    Chart as ChartJS,
    Legend,
    LinearScale,
    Tooltip,
} from 'chart.js';
import {
    ArrowsRightLeftIcon,
    ChartBarIcon,
    ChartPieIcon,
    ChatBubbleLeftRightIcon,
    CheckCircleIcon,
    ClockIcon,
    ExclamationCircleIcon,
    ExclamationTriangleIcon,
    FingerPrintIcon,
    IdentificationIcon,
    NoSymbolIcon,
    PauseCircleIcon,
    PhoneIcon,
    PhoneXMarkIcon,
    QuestionMarkCircleIcon,
    QueueListIcon,
    StopCircleIcon,
    WrenchScrewdriverIcon,
} from '@heroicons/vue/24/outline';
import { currentLocale, trans } from '@i18n';
import MainLayout from '../Layouts/MainLayout.vue';
import DatePicker from './components/general/DatePicker.vue';
import Notification from './components/notifications/Notification.vue';

ChartJS.register(ArcElement, BarElement, CategoryScale, LinearScale, Tooltip, Legend);

const PanelHeader = defineComponent({
    name: 'PanelHeader',
    props: {
        icon: { type: [Object, Function], required: true },
        title: { type: String, required: true },
        color: { type: String, required: true },
        background: { type: String, required: true },
        as: { type: String, default: 'h2' },
    },
    setup(props, { slots }) {
        return () => h('div', { class: 'flex items-center gap-3' }, [
            h('span', {
                class: 'flex h-10 w-10 shrink-0 items-center justify-center rounded-lg',
                style: { backgroundColor: props.background },
            }, [
                h(props.icon, {
                    class: 'h-5 w-5',
                    style: { color: props.color },
                    'aria-hidden': 'true',
                }),
            ]),
            h(props.as, { class: 'text-xs font-semibold uppercase tracking-wide text-gray-600' }, props.title),
            slots.default ? h('div', { class: 'ml-auto flex min-w-0 items-center gap-2' }, slots.default()) : null,
        ]);
    },
});

const props = defineProps({
    startPeriod: String,
    endPeriod: String,
    timezone: String,
    routes: Object,
    options: {
        type: Object,
        default: () => ({ queues: [], ring_groups: [], extensions: [] }),
    },
});

const DIRECTION_COLORS = {
    inbound: '#0284c7',
    outbound: '#4f46e5',
    local: '#d97706',
    unclassified: '#9ca3af',
};

const RESULT_COLORS = {
    answered: '#0d9488',
    cancelled: '#4f46e5',
    abandoned: '#e11d48',
    not_answered: '#d97706',
    flow_closed: '#c026d3',
    technical_failure: '#4d7c0f',
    other: '#9ca3af',
};

const RESULT_KEYS = [
    'answered',
    'cancelled',
    'abandoned',
    'not_answered',
    'flow_closed',
    'technical_failure',
    'other',
];

const KPI_CARD_STYLES = {
    total: { color: '#047857', background: '#d1fae5', icon: PhoneIcon },
    answer_rate: { color: '#0f766e', background: '#ccfbf1', icon: CheckCircleIcon },
    minutes: { color: '#4338ca', background: '#e0e7ff', icon: ClockIcon },
    avg_talk: { color: '#0369a1', background: '#e0f2fe', icon: ChatBubbleLeftRightIcon },
    avg_wait: { color: '#b45309', background: '#fef3c7', icon: PauseCircleIcon },
    unique_calls: { color: '#6d28d9', background: '#ede9fe', icon: FingerPrintIcon },
};

const RESULT_CARD_STYLES = {
    answered: { color: '#0f766e', icon: CheckCircleIcon },
    cancelled: { color: '#4338ca', icon: NoSymbolIcon },
    abandoned: { color: '#be123c', icon: PhoneXMarkIcon },
    not_answered: { color: '#b45309', icon: ExclamationCircleIcon },
    flow_closed: { color: '#a21caf', icon: StopCircleIcon },
    technical_failure: { color: '#3f6212', icon: ExclamationTriangleIcon },
    other: { color: '#4b5563', icon: QuestionMarkCircleIcon },
};

const hexToRgba = (hex, alpha) => {
    const raw = String(hex).replace('#', '');
    const normalized = raw.length === 3 ? raw.split('').map((char) => char + char).join('') : raw;
    const value = parseInt(normalized, 16);
    if (!Number.isFinite(value) || normalized.length !== 6) {
        return `rgba(156, 163, 175, ${alpha})`;
    }

    return `rgba(${(value >> 16) & 255}, ${(value >> 8) & 255}, ${value & 255}, ${alpha})`;
};

const resultCardStyle = (key) => {
    const style = RESULT_CARD_STYLES[key] ?? RESULT_CARD_STYLES.other;
    return {
        ...style,
        background: hexToRgba(RESULT_COLORS[key] ?? '#9ca3af', 0.14),
    };
};

const directionOptions = computed(() => [
    { value: 'inbound', name: trans('Inbound') },
    { value: 'outbound', name: trans('Outbound') },
    { value: 'local', name: trans('Local') },
    { value: 'unclassified', name: trans('Unclassified') },
]);

const resultOptions = computed(() => [
    { value: null, name: trans('All results') },
    { value: 'answered', name: trans('Answered calls') },
    { value: 'cancelled', name: trans('Immediate cancellations') },
    { value: 'abandoned', name: trans('Abandoned by caller') },
    { value: 'not_answered', name: trans('Unanswered by team') },
    { value: 'flow_closed', name: trans('Closed by call flow') },
    { value: 'technical_failure', name: trans('Technical failures') },
    { value: 'other', name: trans('Other / review') },
]);

const resultLabel = (key) => resultOptions.value.find((item) => item.value === key)?.name ?? key;

const statusOptions = computed(() => [
    { value: 'answered', name: trans('Answered') },
    { value: 'unanswered', name: trans('Unanswered') },
    { value: 'no_answer', name: trans('No Answer') },
    { value: 'cancelled', name: trans('Cancelled') },
    { value: 'voicemail', name: trans('Voicemail message left') },
    { value: 'missed call', name: trans('Missed Call') },
    { value: 'abandoned', name: trans('Abandoned') },
    { value: 'queue_exited', name: trans('Exited queue') },
    { value: 'queue_timeout', name: trans('Timed out') },
    { value: 'queue_other', name: trans('Other queue outcome') },
    { value: 'callback_requested', name: trans('Callback requested') },
]);

const otherReasonLabel = (key) => {
    switch (key) {
        case 'ivr_abandoned':
            return trans('Hung up in IVR');
        case 'announcement':
            return trans('Heard a recorded announcement');
        case 'voicemail':
            return trans('Went to voicemail');
        case 'pickup':
            return trans('Call pickup code (*8)');
        case 'busy':
            return trans('Busy destination');
        case 'external_not_completed':
            return trans('External call not completed');
        case 'no_destination':
            return trans('Dialed number without destination');
        case 'unidentified':
            return trans('No reason identified');
        default:
            return key;
    }
};

const startLocal = moment.utc(props.startPeriod).tz(props.timezone);
const endLocal = moment.utc(props.endPeriod).tz(props.timezone);

const defaultDateRange = () => [
    startLocal.clone().startOf('day').toISOString(),
    endLocal.clone().endOf('day').toISOString(),
];

const emptyResults = () =>
    RESULT_KEYS.map((key) => ({ key, total: 0, percent: null, minutes: 0 }));

const emptyDashboard = () => ({
    period: null,
    kpis: {
        total: 0,
        answered: 0,
        answer_rate: null,
        minutes: 0,
        avg_talk_seconds: null,
        avg_wait_seconds: null,
        min_talk_seconds: null,
        max_talk_seconds: null,
        min_wait_seconds: null,
        max_wait_seconds: null,
        unique_calls: 0,
    },
    results: emptyResults(),
    other_reasons: [],
    directions: [],
    statuses: [],
    series: { granularity: 'day', buckets: [], series: [] },
    rankings: { queues: [], ring_groups: [], extensions: [] },
});

const filterData = ref({
    dateRange: defaultDateRange(),
    direction: null,
    call_center_queue_uuid: null,
    ring_group_uuid: null,
    extension_uuid: null,
    result: null,
});

const dashboard = ref(emptyDashboard());
const loading = ref(true);
const loaded = ref(false);

const notificationShow = ref(false);
const notificationType = ref(null);
const notificationMessages = ref(null);

const hideNotification = () => {
    notificationShow.value = false;
    notificationType.value = null;
    notificationMessages.value = null;
};

const showNotification = (type, messages = null) => {
    notificationType.value = type;
    notificationMessages.value = messages;
    notificationShow.value = true;
};

const handleErrorResponse = (error) => {
    if (error.response) {
        showNotification(
            'error',
            error.response.data?.errors || error.response.data?.messages || { request: [error.message] }
        );
    } else if (error.request) {
        showNotification('error', { request: [error.message] });
    } else {
        showNotification('error', { request: [error.message] });
    }
};

const kpis = computed(() => dashboard.value.kpis);
const results = computed(() => dashboard.value.results ?? []);
const otherReasons = computed(() => dashboard.value.other_reasons ?? []);
const statuses = computed(() => dashboard.value.statuses ?? []);
const period = computed(() => dashboard.value.period);
const hasCalls = computed(() => Number(kpis.value.total) > 0);

const hasValue = (value) => value !== null && value !== undefined;

const performanceCards = computed(() => {
    const summary = kpis.value;
    const answeredMinutes = Number(results.value.find((row) => row.key === 'answered')?.minutes ?? 0);
    const otherMinutes = Math.max(0, Number(summary.minutes ?? 0) - answeredMinutes);
    const directionLines = (dashboard.value.directions ?? [])
        .filter((row) => Number(row.total) > 0)
        .map((row) => `${formatNumber(row.total)} ${directionLabel(row.key)}`);

    const talkLines = [];
    if (hasValue(summary.min_talk_seconds)) {
        talkLines.push(trans('Shortest call: :duration', { duration: formatDuration(summary.min_talk_seconds) }));
    }
    if (hasValue(summary.max_talk_seconds)) {
        talkLines.push(trans('Longest call: :duration', { duration: formatDuration(summary.max_talk_seconds) }));
    }
    const waitLines = [];
    if (hasValue(summary.min_wait_seconds)) {
        waitLines.push(trans('Shortest wait: :duration', { duration: formatDuration(summary.min_wait_seconds) }));
    }
    if (hasValue(summary.max_wait_seconds)) {
        waitLines.push(trans('Longest wait: :duration', { duration: formatDuration(summary.max_wait_seconds) }));
    }
    const answeredBase = trans('Base: :base', { base: trans('answered calls') });

    return [
        {
            key: 'total',
            title: trans('Total calls'),
            ...KPI_CARD_STYLES.total,
            value: formatNumber(summary.total),
            lines: directionLines,
        },
        {
            key: 'answer_rate',
            title: trans('Answer rate'),
            ...KPI_CARD_STYLES.answer_rate,
            value: formatPercent(summary.answer_rate),
            lines: [
                trans(':answered answered of :total', {
                    answered: formatNumber(summary.answered),
                    total: formatNumber(summary.total),
                }),
            ],
        },
        {
            key: 'minutes',
            title: trans('Minutes'),
            ...KPI_CARD_STYLES.minutes,
            value: formatMinutes(summary.minutes),
            lines: [
                trans(':minutes in answered calls', { minutes: formatMinutes(answeredMinutes) }),
                trans(':minutes in other calls', { minutes: formatMinutes(otherMinutes) }),
            ],
        },
        {
            key: 'avg_talk',
            title: trans('Average talk time'),
            ...KPI_CARD_STYLES.avg_talk,
            value: formatDuration(summary.avg_talk_seconds),
            lines: [...talkLines, answeredBase],
        },
        {
            key: 'avg_wait',
            title: trans('Average wait time'),
            ...KPI_CARD_STYLES.avg_wait,
            value: formatDuration(summary.avg_wait_seconds),
            lines: [...waitLines, answeredBase],
        },
        {
            key: 'unique_calls',
            title: trans('Unique calls'),
            ...KPI_CARD_STYLES.unique_calls,
            value: formatNumber(summary.unique_calls),
            lines: [trans('Base: :base', { base: trans('All filtered calls') })],
        },
    ];
});

const resultCards = computed(() => results.value.map((row) => ({
    key: row.key,
    title: resultLabel(row.key),
    ...resultCardStyle(row.key),
    value: formatNumber(row.total),
    lines: [
        trans(':percent of total', { percent: formatPercent(row.percent) }),
        formatMinutes(row.minutes),
    ],
})));

const FALLBACK_LOCALE = 'en-us';

const activeLocale = () => {
    const value = currentLocale.value;
    if (typeof value !== 'string' || value.trim() === '') {
        return FALLBACK_LOCALE;
    }

    const normalized = value.trim().replace(/_/g, '-');
    try {
        Intl.getCanonicalLocales(normalized);
        return normalized;
    } catch {
        return FALLBACK_LOCALE;
    }
};
const pad2 = (value) => String(value).padStart(2, '0');

const parseBucket = (bucket) => {
    const [datePart, hourPart] = String(bucket).split(' ');
    const [year, month, day] = datePart.split('-').map(Number);
    return {
        year,
        month,
        day,
        hour: hourPart === undefined ? null : Number(hourPart),
    };
};

const formatBucketLabel = (bucket, hourly) => {
    const locale = activeLocale();
    const { year, month, day, hour } = parseBucket(bucket);

    if (locale.toLowerCase() === 'pt-br') {
        return hourly
            ? `${pad2(day)}/${pad2(month)} ${pad2(hour)}h`
            : `${pad2(day)}/${pad2(month)}/${year}`;
    }

    const date = new Date(year, month - 1, day, hourly ? (hour ?? 0) : 0);
    if (hourly) {
        return new Intl.DateTimeFormat(locale, {
            day: '2-digit',
            month: '2-digit',
            hour: '2-digit',
            hour12: false,
        }).format(date);
    }

    return new Intl.DateTimeFormat(locale, {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
    }).format(date);
};

const formatMomentDate = (value) => {
    const locale = activeLocale();
    if (locale.toLowerCase() === 'pt-br') {
        return value.format('DD/MM/YYYY');
    }

    return new Intl.DateTimeFormat(locale, {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
    }).format(value.toDate());
};

const datePickerFormat = computed(() => {
    const locale = activeLocale();
    if (locale.toLowerCase() === 'pt-br') {
        return 'dd/MM/yyyy';
    }

    const tokens = { day: 'dd', month: 'MM', year: 'yyyy' };
    const parts = new Intl.DateTimeFormat(locale, {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
    }).formatToParts(new Date(2024, 0, 2));
    const separator = parts.find((part) => part.type === 'literal')?.value ?? '/';
    const ordered = parts.filter((part) => tokens[part.type]).map((part) => tokens[part.type]);

    return ordered.length > 0 ? ordered.join(separator) : 'MM/dd/yyyy';
});

const periodLabel = computed(() => {
    if (!period.value) return '';
    const start = moment.utc(period.value.start).tz(props.timezone);
    const end = moment.utc(period.value.end).tz(props.timezone);
    return `${formatMomentDate(start)} – ${formatMomentDate(end)}`;
});

const directionLabel = (key) => {
    switch (key) {
        case 'inbound':
            return trans('Inbound');
        case 'outbound':
            return trans('Outbound');
        case 'local':
            return trans('Local');
        case 'unclassified':
            return trans('Unclassified');
        default:
            return key;
    }
};

const statusLabel = (key) => {
    if (key === 'unknown') return trans('Unknown');
    const extraLabels = {
        busy: trans('Busy'),
        failed: trans('Failed'),
        missed: trans('Missed'),
    };
    const option = statusOptions.value.find((item) => item.value === key);
    return option ? option.name : (extraLabels[key] ?? key);
};

const formatNumber = (value) => new Intl.NumberFormat(activeLocale()).format(Number(value ?? 0));
const formatDecimal = (value) => new Intl.NumberFormat(activeLocale(), {
    minimumFractionDigits: 1,
    maximumFractionDigits: 1,
}).format(Number(value));
const formatPercent = (rate) => {
    if (rate === null || rate === undefined) return '—';
    return `${formatDecimal(Number(rate) * 100)}%`;
};
const formatDuration = (value) => {
    if (value === null || value === undefined) return '—';
    const seconds = Math.round(Number(value));
    if (!Number.isFinite(seconds) || seconds < 0) return '—';
    return trans(':minutes min :seconds s', {
        minutes: Math.floor(seconds / 60),
        seconds: pad2(seconds % 60),
    });
};
const formatMinutes = (value) => {
    if (value === null || value === undefined) return '—';
    return `${formatDecimal(value)} min`;
};
const formatAverage = (value) => new Intl.NumberFormat(activeLocale(), {
    maximumFractionDigits: 1,
}).format(Number(value ?? 0));

const timelineBuckets = computed(() => dashboard.value.series?.buckets ?? []);
const timelineSeries = computed(() => dashboard.value.series?.series ?? []);
const timelineHourly = computed(() => dashboard.value.series?.granularity === 'hour');

const timelineBucketTotals = computed(() => timelineBuckets.value.map((_, index) => (
    timelineSeries.value.reduce((sum, item) => sum + Number(item.data?.[index] ?? 0), 0)
)));

const timelineSummary = computed(() => {
    const totals = timelineBucketTotals.value;
    const total = totals.reduce((sum, value) => sum + value, 0);
    const averageText = formatAverage(totals.length > 0 ? total / totals.length : 0);
    const averageLine = timelineHourly.value
        ? trans('Average: :value per hour', { value: averageText })
        : trans('Average: :value per day', { value: averageText });

    let peakIndex = -1;
    let peakTotal = 0;
    totals.forEach((value, index) => {
        if (value > peakTotal) {
            peakTotal = value;
            peakIndex = index;
        }
    });

    const peakLine = peakIndex >= 0
        ? trans('Peak: :period (:total)', {
            period: formatBucketLabel(timelineBuckets.value[peakIndex], timelineHourly.value),
            total: formatNumber(peakTotal),
        })
        : '';

    return { total, averageLine, peakLine };
});

const timelineChartData = computed(() => {
    const buckets = timelineBuckets.value;
    const hourly = timelineHourly.value;
    const datasets = timelineSeries.value
        .filter((item) => (item.data ?? []).reduce((sum, value) => sum + Number(value ?? 0), 0) > 0)
        .map((item) => ({
            label: resultLabel(item.key),
            data: item.data ?? [],
            backgroundColor: RESULT_COLORS[item.key] ?? '#9ca3af',
            borderColor: '#FFFFFF',
            borderWidth: (context) => {
                const value = Number(context.raw ?? 0);
                if (value <= 0) {
                    return 0;
                }
                const chart = context.chart;
                const yScale = chart?.scales?.y;
                if (!yScale) {
                    return 0;
                }
                let base = 0;
                const datasets = chart.data?.datasets ?? [];
                for (let i = 0; i < (context.datasetIndex ?? 0); i += 1) {
                    const other = datasets[i];
                    if ((other.stack ?? 'default') === (context.dataset.stack ?? 'default')) {
                        base += Number(other.data?.[context.dataIndex] ?? 0);
                    }
                }
                const segmentHeight = Math.abs(
                    yScale.getPixelForValue(base) - yScale.getPixelForValue(base + value),
                );
                return segmentHeight >= 6 ? { top: 2, right: 0, bottom: 0, left: 0 } : 0;
            },
            borderSkipped: false,
            stack: 'calls',
            borderRadius: 4,
            maxBarThickness: 24,
        }));

    return {
        labels: buckets.map((bucket) => formatBucketLabel(bucket, hourly)),
        datasets,
    };
});

const directionRows = computed(() => {
    const rows = (dashboard.value.directions ?? []).filter((row) => Number(row.total) > 0);
    const total = rows.reduce((sum, row) => sum + Number(row.total), 0);
    return rows.map((row) => ({
        ...row,
        percent: total > 0 ? Number(row.total) / total : null,
    }));
});

const directionTotal = computed(() => directionRows.value.reduce((sum, row) => sum + Number(row.total), 0));

const directionChartData = computed(() => {
    const rows = directionRows.value;
    return {
        labels: rows.map((row) => directionLabel(row.key)),
        datasets: [
            {
                data: rows.map((row) => row.total),
                backgroundColor: rows.map((row) => DIRECTION_COLORS[row.key] ?? '#9ca3af'),
                borderWidth: 0,
                borderRadius: rows.length > 1 ? 8 : 0,
                spacing: rows.length > 1 ? 3 : 0,
            },
        ],
    };
});

const chartTooltipBase = () => ({
    backgroundColor: '#FFFFFF',
    titleColor: '#111827',
    bodyColor: '#374151',
    footerColor: '#374151',
    borderColor: '#E5E7EB',
    borderWidth: 1,
    padding: 10,
    cornerRadius: 8,
    displayColors: true,
    usePointStyle: true,
    pointStyle: 'rectRounded',
    boxWidth: 8,
    boxHeight: 8,
});

const timelineChartOptions = computed(() => ({
    responsive: true,
    maintainAspectRatio: false,
    interaction: { mode: 'index', intersect: false },
    plugins: {
        legend: {
            position: 'bottom',
            labels: {
                usePointStyle: true,
                pointStyle: 'rectRounded',
                boxWidth: 8,
                boxHeight: 8,
                padding: 16,
                color: '#6B7280',
                font: { family: 'Nunito, sans-serif', size: 12 },
            },
        },
        tooltip: {
            ...chartTooltipBase(),
            filter: (item) => Number(item.raw ?? 0) > 0,
            callbacks: {
                label: (context) => `${context.dataset.label}: ${formatNumber(context.parsed.y)}`,
                footer: (items) => trans('Total: :total', {
                    total: formatNumber(items.reduce((sum, item) => sum + Number(item.raw ?? 0), 0)),
                }),
            },
        },
    },
    scales: {
        x: {
            stacked: true,
            grid: { display: false },
            border: { display: false },
            ticks: {
                color: '#6B7280',
                maxRotation: 0,
                autoSkip: true,
                font: { family: 'Nunito, sans-serif', size: 12 },
            },
        },
        y: {
            stacked: true,
            beginAtZero: true,
            grid: { color: '#F3F4F6', drawTicks: false },
            border: { display: false },
            ticks: {
                precision: 0,
                color: '#6B7280',
                padding: 8,
                font: { family: 'Nunito, sans-serif', size: 12 },
            },
        },
    },
}));

const doughnutChartOptions = computed(() => ({
    responsive: true,
    maintainAspectRatio: false,
    cutout: '76%',
    plugins: {
        legend: { display: false },
        tooltip: {
            ...chartTooltipBase(),
            callbacks: {
                label: (context) => {
                    const percent = directionRows.value[context.dataIndex]?.percent;
                    return `${context.label}: ${formatNumber(context.parsed)} (${formatPercent(percent)})`;
                },
            },
        },
    },
}));

const rankingSections = computed(() => [
    {
        key: 'queues',
        title: trans('Top queues'),
        rows: dashboard.value.rankings?.queues ?? [],
        icon: QueueListIcon,
        color: '#0369a1',
        background: '#e0f2fe',
    },
    {
        key: 'ring_groups',
        title: trans('Top ring groups'),
        rows: dashboard.value.rankings?.ring_groups ?? [],
        icon: PhoneIcon,
        color: '#047857',
        background: '#d1fae5',
    },
    {
        key: 'extensions',
        title: trans('Top extensions'),
        rows: dashboard.value.rankings?.extensions ?? [],
        icon: IdentificationIcon,
        color: '#6d28d9',
        background: '#ede9fe',
    },
]);

const buildFilterPayload = () => {
    const filters = filterData.value;
    return {
        dateRange: filters.dateRange,
        direction: filters.direction?.value ?? null,
        call_center_queue_uuid: filters.call_center_queue_uuid?.value ?? null,
        ring_group_uuid: filters.ring_group_uuid?.value ?? null,
        extension_uuid: filters.extension_uuid?.value ?? null,
        result: filters.result?.value ?? null,
    };
};

const fetchData = () => {
    loading.value = true;
    axios
        .get(props.routes.data_route, { params: { filter: buildFilterPayload() } })
        .then((response) => {
            dashboard.value = response.data;
            loaded.value = true;
        })
        .catch(handleErrorResponse)
        .finally(() => {
            loading.value = false;
        });
};

const handleUpdateDateRange = (newDateRange) => {
    filterData.value.dateRange = newDateRange;
};

const handleFiltersReset = () => {
    filterData.value = {
        dateRange: defaultDateRange(),
        direction: null,
        call_center_queue_uuid: null,
        ring_group_uuid: null,
        extension_uuid: null,
        result: null,
    };
    fetchData();
};

onMounted(() => {
    fetchData();
});
</script>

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

                <div class="mb-6 grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6">
                    <div class="rounded-lg bg-white p-4 shadow-sm ring-1 ring-gray-200">
                        <p class="text-xs font-medium uppercase tracking-wide text-gray-500">{{ $t('Total calls') }}</p>
                        <p v-if="loading" class="mt-2 h-7 w-20 animate-pulse rounded bg-gray-100"></p>
                        <p v-else class="mt-2 text-2xl font-semibold tabular-nums text-gray-950">{{ formatNumber(kpis.total) }}</p>
                        <p class="mt-1 text-xs text-gray-500">{{ $t('Base: :base', { base: $t('All filtered calls') }) }}</p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm ring-1 ring-gray-200">
                        <p class="text-xs font-medium uppercase tracking-wide text-gray-500">{{ $t('Answer rate') }}</p>
                        <p v-if="loading" class="mt-2 h-7 w-20 animate-pulse rounded bg-gray-100"></p>
                        <p v-else class="mt-2 text-2xl font-semibold tabular-nums text-gray-950">{{ formatPercent(kpis.answer_rate) }}</p>
                        <p class="mt-1 text-xs text-gray-500">{{ $t('Base: :base', { base: $t('Answered calls') + ' / ' + $t('Total calls') }) }}</p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm ring-1 ring-gray-200">
                        <p class="text-xs font-medium uppercase tracking-wide text-gray-500">{{ $t('Minutes') }}</p>
                        <p v-if="loading" class="mt-2 h-7 w-20 animate-pulse rounded bg-gray-100"></p>
                        <p v-else class="mt-2 text-2xl font-semibold tabular-nums text-gray-950">{{ formatMinutes(kpis.minutes) }}</p>
                        <p class="mt-1 text-xs text-gray-500">{{ $t('Base: :base', { base: $t('All filtered calls') }) }}</p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm ring-1 ring-gray-200">
                        <p class="text-xs font-medium uppercase tracking-wide text-gray-500">{{ $t('Average talk time') }}</p>
                        <p v-if="loading" class="mt-2 h-7 w-20 animate-pulse rounded bg-gray-100"></p>
                        <p v-else class="mt-2 text-2xl font-semibold tabular-nums text-gray-950">{{ formatSeconds(kpis.avg_talk_seconds) }}</p>
                        <p class="mt-1 text-xs text-gray-500">{{ $t('Base: :base', { base: $t('Answered calls') }) }}</p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm ring-1 ring-gray-200">
                        <p class="text-xs font-medium uppercase tracking-wide text-gray-500">{{ $t('Average wait time') }}</p>
                        <p v-if="loading" class="mt-2 h-7 w-20 animate-pulse rounded bg-gray-100"></p>
                        <p v-else class="mt-2 text-2xl font-semibold tabular-nums text-gray-950">{{ formatSeconds(kpis.avg_wait_seconds) }}</p>
                        <p class="mt-1 text-xs text-gray-500">{{ $t('Base: :base', { base: $t('Answered calls') }) }}</p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm ring-1 ring-gray-200">
                        <p class="text-xs font-medium uppercase tracking-wide text-gray-500">{{ $t('Unique calls') }}</p>
                        <p v-if="loading" class="mt-2 h-7 w-20 animate-pulse rounded bg-gray-100"></p>
                        <p v-else class="mt-2 text-2xl font-semibold tabular-nums text-gray-950">{{ formatNumber(kpis.unique_calls) }}</p>
                        <p class="mt-1 text-xs text-gray-500">{{ $t('Base: :base', { base: $t('All filtered calls') }) }}</p>
                    </div>
                </div>

                <div class="mb-6 grid grid-cols-2 gap-4 sm:grid-cols-4 xl:grid-cols-7">
                    <div
                        v-for="row in results"
                        :key="row.key"
                        class="rounded-lg bg-white p-4 shadow-sm ring-1 ring-gray-200"
                    >
                        <p class="text-xs font-medium uppercase tracking-wide text-gray-500">{{ resultLabel(row.key) }}</p>
                        <p v-if="loading" class="mt-2 h-7 w-16 animate-pulse rounded bg-gray-100"></p>
                        <template v-else>
                            <p class="mt-2 text-2xl font-semibold tabular-nums text-gray-950">{{ formatNumber(row.total) }}</p>
                            <p class="mt-1 text-xs text-gray-500">{{ formatPercent(row.percent) }}</p>
                        </template>
                    </div>
                </div>

                <section class="mb-6 rounded-lg bg-white p-5 shadow-sm ring-1 ring-gray-200">
                    <div class="mb-4 flex items-baseline justify-between gap-3">
                        <h2 class="text-sm font-semibold text-gray-950">{{ $t('Calls over time') }}</h2>
                        <span v-if="loaded && period" class="text-xs text-gray-500">{{ periodLabel }}</span>
                    </div>
                    <div v-if="loading" class="flex h-72 items-center justify-center text-sm text-gray-500">
                        {{ $t('Loading...') }}
                    </div>
                    <div v-else-if="!hasCalls" class="flex h-72 items-center justify-center text-sm text-gray-500">
                        {{ $t('No calls found for this period.') }}
                    </div>
                    <div v-else class="h-72">
                        <Bar :data="timelineChartData" :options="timelineChartOptions" />
                    </div>
                </section>

                <div class="mb-6 grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <section class="rounded-lg bg-white p-5 shadow-sm ring-1 ring-gray-200">
                        <h2 class="mb-4 text-sm font-semibold text-gray-950">{{ $t('By direction') }}</h2>
                        <div v-if="loading" class="flex h-64 items-center justify-center text-sm text-gray-500">
                            {{ $t('Loading...') }}
                        </div>
                        <div v-else-if="!hasCalls" class="flex h-64 items-center justify-center text-sm text-gray-500">
                            {{ $t('No calls found for this period.') }}
                        </div>
                        <div v-else class="h-64">
                            <Doughnut :data="directionChartData" :options="doughnutChartOptions" />
                        </div>
                    </section>

                    <section class="rounded-lg bg-white p-5 shadow-sm ring-1 ring-gray-200">
                        <h2 class="mb-4 text-sm font-semibold text-gray-950">{{ $t('By result') }}</h2>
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
                                            <span class="mr-2 inline-block h-2.5 w-2.5 rounded-full" :style="{ backgroundColor: RESULT_COLORS[row.key] ?? '#9ca3af' }"></span>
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
                    <h2 class="mb-4 text-sm font-semibold text-gray-950">{{ $t('Other / review - by reason') }}</h2>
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
                        class="overflow-hidden rounded-lg bg-white shadow-sm ring-1 ring-gray-200"
                    >
                        <div class="border-b border-gray-100 px-5 py-3">
                            <h2 class="text-sm font-semibold text-gray-950">{{ section.title }}</h2>
                        </div>
                        <div v-if="loading" class="px-5 py-8 text-center text-sm text-gray-500">
                            {{ $t('Loading...') }}
                        </div>
                        <div v-else-if="section.rows.length === 0" class="px-5 py-8 text-center text-sm text-gray-500">
                            {{ $t('No calls found for this period.') }}
                        </div>
                        <div v-else class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-100 text-sm">
                                <thead class="bg-gray-50">
                                    <tr class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                                        <th class="px-5 py-2">{{ $t('Name') }}</th>
                                        <th class="px-3 py-2 text-right">{{ $t('Total') }}</th>
                                        <th class="px-5 py-2 text-right">{{ $t('Answered calls') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <tr v-for="row in section.rows" :key="row.uuid" class="hover:bg-gray-50">
                                        <td class="max-w-xs truncate px-5 py-2 text-gray-900" :title="row.label">{{ row.label }}</td>
                                        <td class="px-3 py-2 text-right tabular-nums text-gray-900">{{ formatNumber(row.total) }}</td>
                                        <td class="px-5 py-2 text-right tabular-nums text-gray-500">{{ formatNumber(row.answered) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>

                <section class="mt-6 rounded-lg bg-white p-5 shadow-sm ring-1 ring-gray-200">
                    <h2 class="mb-3 text-sm font-semibold text-gray-950">{{ $t('Technical status (FS PBX)') }}</h2>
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
import { computed, onMounted, ref } from 'vue';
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
import { currentLocale, trans } from '@i18n';
import MainLayout from '../Layouts/MainLayout.vue';
import DatePicker from './components/general/DatePicker.vue';
import Notification from './components/notifications/Notification.vue';

ChartJS.register(ArcElement, BarElement, CategoryScale, LinearScale, Tooltip, Legend);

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
    inbound: '#0891b2',
    outbound: '#a5b4fc',
    local: '#e879f9',
    unclassified: '#9ca3af',
};

const RESULT_COLORS = {
    answered: '#10b981',
    cancelled: '#94a3b8',
    abandoned: '#ef4444',
    not_answered: '#fb7185',
    flow_closed: '#7c3aed',
    technical_failure: '#f59e0b',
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
const formatSeconds = (value) => {
    if (value === null || value === undefined) return '—';
    return `${formatDecimal(value)} s`;
};
const formatMinutes = (value) => {
    if (value === null || value === undefined) return '—';
    return `${formatDecimal(value)} min`;
};

const timelineChartData = computed(() => {
    const buckets = dashboard.value.series?.buckets ?? [];
    const series = dashboard.value.series?.series ?? [];
    const hourly = dashboard.value.series?.granularity === 'hour';
    return {
        labels: buckets.map((bucket) => formatBucketLabel(bucket, hourly)),
        datasets: series.map((item) => ({
            label: resultLabel(item.key),
            data: item.data,
            backgroundColor: RESULT_COLORS[item.key] ?? '#9ca3af',
            stack: 'calls',
            borderRadius: 2,
        })),
    };
});

const directionChartData = computed(() => {
    const rows = dashboard.value.directions ?? [];
    return {
        labels: rows.map((row) => directionLabel(row.key)),
        datasets: [
            {
                data: rows.map((row) => row.total),
                backgroundColor: rows.map((row) => DIRECTION_COLORS[row.key] ?? '#9ca3af'),
                borderWidth: 0,
            },
        ],
    };
});

const timelineChartOptions = {
    responsive: true,
    maintainAspectRatio: false,
    interaction: { mode: 'index', intersect: false },
    plugins: { legend: { position: 'bottom' } },
    scales: {
        x: { stacked: true, grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true } },
        y: { stacked: true, beginAtZero: true, ticks: { precision: 0 } },
    },
};

const doughnutChartOptions = {
    responsive: true,
    maintainAspectRatio: false,
    plugins: { legend: { position: 'bottom' } },
};

const rankingSections = computed(() => [
    {
        key: 'queues',
        title: trans('Top queues'),
        rows: dashboard.value.rankings?.queues ?? [],
    },
    {
        key: 'ring_groups',
        title: trans('Top ring groups'),
        rows: dashboard.value.rankings?.ring_groups ?? [],
    },
    {
        key: 'extensions',
        title: trans('Top extensions'),
        rows: dashboard.value.rankings?.extensions ?? [],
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

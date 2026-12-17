<template>
    <TransitionRoot as="div" :show="show">
        <Dialog as="div" class="relative z-10" @close="emit('close')">
            <TransitionChild as="div" enter="ease-out duration-300" enter-from="opacity-0" enter-to="opacity-100"
                leave="ease-in duration-200" leave-from="opacity-100" leave-to="opacity-0">
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75 transition-opacity" />
            </TransitionChild>

            <div class="fixed inset-0 z-10 w-screen overflow-y-auto">
                <div class="flex min-h-full items-end justify-center p-4 text-center sm:items-center sm:p-0">
                    <TransitionChild as="template" enter="ease-out duration-300"
                        enter-from="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                        enter-to="opacity-100 translate-y-0 sm:scale-100" leave="ease-in duration-200"
                        leave-from="opacity-100 translate-y-0 sm:scale-100"
                        leave-to="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95">
                        <DialogPanel
                            class="relative transform rounded-lg bg-white px-4 pb-4 pt-5 text-left shadow-xl transition-all sm:my-8 sm:w-full sm:max-w-3xl sm:p-6">
                            <DialogTitle as="h3" class="mb-4 pr-8 text-base font-semibold leading-6 text-gray-900">
                                {{ header }}
                            </DialogTitle>

                            <div class="absolute right-0 top-0 pr-4 pt-4 sm:block">
                                <button type="button"
                                    class="rounded-md bg-white text-gray-400 hover:text-gray-500 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                                    @click="emit('close')">
                                    <span class="sr-only">{{ $t('Close') }}</span>
                                    <XMarkIcon class="h-6 w-6" aria-hidden="true" />
                                </button>
                            </div>

                            <div v-if="loading" class="w-full py-10">
                                <div class="flex justify-center items-center space-x-3">
                                    <svg class="animate-spin h-10 w-10 text-blue-600" xmlns="http://www.w3.org/2000/svg"
                                        fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                                        <path class="opacity-75" fill="currentColor"
                                            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
                                    </svg>
                                    <div class="text-lg text-blue-600 m-auto">{{ $t('Loading...') }}</div>
                                </div>
                            </div>

                            <Vueform v-if="!loading" :key="formRenderKey" ref="form$" :endpoint="submitForm"
                                @mounted="form => form.disableValidation()" @success="handleSuccess"
                                @error="handleError" @response="handleResponse" :display-errors="false"
                                :validate="false" :validate-on="''" :float-placeholders="false" :default="defaultValues">
                                <template #empty>
                                    <FormElements>
                                        <StaticElement name="identity_header" tag="h4" :content="$t('Contact')" />

                                        <TextElement name="first_name" :label="$t('First name')" :floating="false"
                                            :columns="{ sm: { container: 6 } }" />
                                        <TextElement name="last_name" :label="$t('Last name')" :floating="false"
                                            :columns="{ sm: { container: 6 } }" />

                                        <SelectElement name="organization" :label="$t('Company')" :items="fetchOrganizations"
                                            :object="true" :create="true" :search="true" :native="false" input-type="search"
                                            autocomplete="off" :strict="false" allow-absent :floating="false"
                                            :placeholder="$t('Select or type a company')"
                                            :columns="{ sm: { container: 6 } }" />
                                        <TextElement name="title" :label="$t('Job title')" :floating="false"
                                            :columns="{ sm: { container: 6 } }" />

                                        <TextElement name="department" :label="$t('Department')" :floating="false"
                                            :columns="{ sm: { container: 6 } }" />
                                        <SelectElement name="visibility" :label="$t('Visibility')" :items="visibilityOptions"
                                            :native="false" :strict="true" :floating="false"
                                            :columns="{ sm: { container: 6 } }" />

                                        <TextareaElement name="notes" :label="$t('Notes')" :rows="2" :floating="false" />

                                        <StaticElement name="phones_header" tag="h4" :content="$t('Phones')" />

                                        <ListElement name="phones" :initial="0" size="sm"
                                            :controls="{ add: true, remove: true }"
                                            :add-classes="{ ListElement: { listItem: 'bg-white p-3 sm:p-4 mb-3 rounded-lg border border-gray-200' } }">
                                            <template #default="{ index }">
                                                <ObjectElement :name="index">
                                                    <HiddenElement name="phone_uuid" />
                                                    <TextElement name="phone_number" :label="$t('Phone number')"
                                                        :floating="false" :columns="{ sm: { container: 6 } }" />
                                                    <SelectElement name="label" :label="$t('Label')" :items="phoneLabelOptions"
                                                        :native="false" :strict="true" :floating="false"
                                                        :columns="{ sm: { container: 6 } }" />
                                                </ObjectElement>
                                            </template>
                                        </ListElement>

                                        <StaticElement name="emails_header" tag="h4" :content="$t('Emails')" />

                                        <ListElement name="emails" :initial="0" size="sm"
                                            :controls="{ add: true, remove: true }"
                                            :add-classes="{ ListElement: { listItem: 'bg-white p-3 sm:p-4 mb-3 rounded-lg border border-gray-200' } }">
                                            <template #default="{ index }">
                                                <ObjectElement :name="index">
                                                    <HiddenElement name="email_uuid" />
                                                    <TextElement name="email_address" :label="$t('Email')" :floating="false"
                                                        :columns="{ sm: { container: 6 } }" />
                                                    <SelectElement name="label" :label="$t('Label')" :items="emailLabelOptions"
                                                        :native="false" :strict="true" :floating="false"
                                                        :columns="{ sm: { container: 6 } }" />
                                                </ObjectElement>
                                            </template>
                                        </ListElement>

                                        <GroupElement name="button_container" />

                                        <ButtonElement name="cancel" :button-label="$t('Cancel')" :secondary="true"
                                            :resets="true" @click="emit('close')" :columns="{ container: 6 }" />
                                        <ButtonElement name="submit" :button-label="$t('Save')" :submits="true"
                                            align="right" :columns="{ container: 6 }" />
                                    </FormElements>
                                </template>
                            </Vueform>
                        </DialogPanel>
                    </TransitionChild>
                </div>
            </div>
        </Dialog>
    </TransitionRoot>
</template>

<script setup>
import { trans } from '@i18n';
import axios from "axios";
import { computed, ref, watch } from "vue";
import { Dialog, DialogPanel, DialogTitle, TransitionChild, TransitionRoot } from "@headlessui/vue";
import { XMarkIcon } from "@heroicons/vue/24/solid";

const props = defineProps({
    show: Boolean,
    options: Object,
    loading: Boolean,
    header: String,
    mode: { type: String, default: "create" },
});

const emit = defineEmits(["close", "error", "success", "refresh-data"]);
const form$ = ref(null);
const formRenderKey = ref(0);

watch(() => props.options, () => {
    formRenderKey.value++;
});

const visibilityOptions = computed(() => [
    { value: "shared", label: trans("Shared with the account") },
    { value: "private", label: trans("Private to me") },
]);

const withLegacyLabelOptions = (options, items) => {
    const known = new Set(options.map((option) => option.value));
    const result = [...options];

    (items ?? []).forEach((item) => {
        const label = item?.label;

        if (typeof label === "string" && label !== "" && !known.has(label) && !result.some((option) => option.value === label)) {
            result.push({ value: label, label });
        }
    });

    return result;
};

const phoneLabelOptions = computed(() => withLegacyLabelOptions([
    { value: "work", label: trans("Work") },
    { value: "mobile", label: trans("Mobile") },
    { value: "fax", label: trans("Fax") },
], props.options?.item?.phones));

const emailLabelOptions = computed(() => withLegacyLabelOptions([
    { value: "work", label: trans("Work") },
    { value: "home", label: trans("Home") },
], props.options?.item?.emails));

const defaultValues = computed(() => {
    const item = props.options?.item ?? {};

    return {
        first_name: item.first_name ?? null,
        last_name: item.last_name ?? null,
        organization: item.organization_uuid
            ? { value: item.organization_uuid, label: item.organization_name ?? "" }
            : null,
        title: item.title ?? null,
        department: item.department ?? null,
        visibility: item.visibility ?? "shared",
        notes: item.notes ?? null,
        phones: (item.phones ?? []).map((phone) => ({
            phone_uuid: phone.phone_uuid ?? null,
            phone_number: phone.phone_number ?? "",
            label: phone.label ?? "work",
        })),
        emails: (item.emails ?? []).map((email) => ({
            email_uuid: email.email_uuid ?? null,
            email_address: email.email_address ?? "",
            label: email.label ?? "work",
        })),
    };
});

const fetchOrganizations = async (query) => {
    const route = props.options?.routes?.organization_options;

    if (!route) {
        return [];
    }

    try {
        const response = await axios.get(route, { params: { query } });
        return response.data ?? [];
    } catch (error) {
        return [];
    }
};

const uuidPattern = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

const submitForm = async (FormData, form) => {
    form.messageBag.clear();
    Object.values(form.elements$).forEach(clearErrorsRecursive);

    const payload = { ...form.requestData };
    const organization = payload.organization;
    delete payload.organization;
    payload.organization_uuid = null;
    payload.organization_name = null;

    if (organization && typeof organization === "object") {
        const value = organization.value ?? null;
        const label = organization.label ?? null;

        if (typeof value === "string" && uuidPattern.test(value)) {
            payload.organization_uuid = value;
        } else if (label || (typeof value === "string" && value.trim() !== "")) {
            payload.organization_name = label || value.trim();
        }
    } else if (typeof organization === "string" && organization.trim() !== "") {
        if (uuidPattern.test(organization.trim())) {
            payload.organization_uuid = organization.trim();
        } else {
            payload.organization_name = organization.trim();
        }
    }

    if (props.mode === "create") {
        return await form.$vueform.services.axios.post(props.options.routes.store_route, payload);
    }

    return await form.$vueform.services.axios.put(props.options.routes.update_route, payload);
};

function clearErrorsRecursive(element) {
    element.messageBag?.clear();
    Object.values(element.children$ ?? {}).forEach(clearErrorsRecursive);
}

const handleResponse = (response, form) => {
    Object.values(form.elements$).forEach(clearErrorsRecursive);

    Object.entries(response.data.errors ?? {}).forEach(([field, messages]) => {
        const target = form.el$(field);

        if (target) {
            target.messageBag.append(messages[0]);
        } else {
            form.messageBag.append(messages[0]);
        }
    });
};

const handleSuccess = (response) => {
    emit("success", "success", response.data.messages);
    emit("refresh-data");
    emit("close");
};

const handleError = (error, details, form) => {
    form.messageBag.clear();

    if (details.type === "submit") {
        emit("error", error);
        return;
    }

    form.messageBag.append(trans('Could not submit form'));
};
</script>

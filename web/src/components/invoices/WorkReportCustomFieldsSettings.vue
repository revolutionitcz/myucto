<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { WorkReportCustomFields, WorkReportCustomKey } from '@/api/invoices'
import { WORK_REPORT_CUSTOM_KEYS } from '@/utils/workReportCustomFields'

const props = defineProps<{ modelValue?: WorkReportCustomFields | null }>()
const emit = defineEmits<{ 'update:modelValue': [value: WorkReportCustomFields] }>()
const { t } = useI18n()
function change(key: WorkReportCustomKey, patch: { enabled?: boolean; label?: string }) {
  emit('update:modelValue', {
    ...props.modelValue,
    [key]: { enabled: false, label: '', ...props.modelValue?.[key], ...patch },
  })
}
</script>

<template>
  <fieldset class="rounded-md border border-neutral-200 p-3 space-y-3" data-test="work-report-custom-settings">
    <legend class="px-1 text-sm font-medium text-neutral-700">{{ t('workReportCustomFields.title') }}</legend>
    <p class="text-xs text-neutral-500">{{ t('workReportCustomFields.hint') }}</p>
    <div v-for="(key, index) in WORK_REPORT_CUSTOM_KEYS" :key="key" class="flex flex-wrap items-center gap-2">
      <label class="flex items-center gap-2 text-sm whitespace-nowrap">
        <input type="checkbox" :checked="modelValue?.[key]?.enabled ?? false" :data-test="`custom-field-enable-${key}`"
          class="rounded border-neutral-300 text-primary-600" @change="change(key, { enabled: ($event.target as HTMLInputElement).checked })" />
        {{ t('workReportCustomFields.use', { number: index + 1 }) }}
      </label>
      <input type="text" :value="modelValue?.[key]?.label ?? ''" maxlength="60"
        :required="modelValue?.[key]?.enabled === true" :aria-label="t('workReportCustomFields.label', { number: index + 1 })"
        :placeholder="t('workReportCustomFields.label', { number: index + 1 })" :data-test="`custom-field-label-${key}`"
        class="min-w-0 flex-1 basis-48 h-9 px-2 border border-neutral-300 rounded text-sm bg-surface"
        @input="change(key, { label: ($event.target as HTMLInputElement).value })" />
    </div>
  </fieldset>
</template>

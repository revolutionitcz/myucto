<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { WorkReportCustomFields, WorkReportDisplayOptions, WorkReportCustomKey } from '@/api/invoices'
import { WORK_REPORT_CUSTOM_KEYS } from '@/utils/workReportCustomFields'

const props = defineProps<{
  item: Partial<Record<WorkReportCustomKey, string | null>>
  definitions?: WorkReportCustomFields | null
  options?: Partial<WorkReportDisplayOptions> | null
  recipient?: boolean
}>()
const { t } = useI18n()
const values = computed(() => WORK_REPORT_CUSTOM_KEYS.flatMap(key => {
  const definition = props.definitions?.[key]
  if (!props.item[key] || (props.recipient && (!definition?.enabled || !props.options?.[key]))) return []
  return [{ key, value: props.item[key], label: definition?.label || key, disabled: !definition?.enabled }]
}))
</script>

<template>
  <div v-if="values.length" class="mt-1 space-y-0.5 text-xs font-normal text-neutral-500" data-test="work-report-custom-values">
    <div v-for="field in values" :key="field.key" class="break-words whitespace-pre-wrap">
      {{ field.label }}: {{ field.value }}<span v-if="field.disabled"> · {{ t('workReportCustomFields.disabled') }}</span>
    </div>
  </div>
</template>

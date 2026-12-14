<script setup lang="ts">
import { computed } from 'vue'
import type { WorkReportCustomFields, WorkReportCustomKey, WorkReportItem } from '@/api/invoices'
import { enabledWorkReportCustomFields } from '@/utils/workReportCustomFields'

const props = defineProps<{ modelValue: WorkReportItem; definitions?: WorkReportCustomFields | null }>()
const emit = defineEmits<{ 'update:modelValue': [value: WorkReportItem] }>()
const fields = computed(() => enabledWorkReportCustomFields(props.definitions))
function update(key: WorkReportCustomKey, event: Event) {
  emit('update:modelValue', { ...props.modelValue, [key]: (event.target as HTMLInputElement).value })
}
</script>

<template>
  <div v-if="fields.length" class="mt-1.5 flex flex-wrap gap-1.5" data-test="work-report-custom-inputs">
    <input v-for="field in fields" :key="field.key" :value="modelValue[field.key] ?? ''"
      type="text" maxlength="255" :placeholder="field.label" :aria-label="field.label"
      :data-test="`work-report-${field.key}`" @input="update(field.key, $event)"
      class="min-w-0 flex-1 basis-36 h-8 px-2 border border-neutral-300 rounded text-xs bg-surface" />
  </div>
</template>

import type { WorkReportCustomFields, WorkReportCustomKey } from '@/api/invoices'

export const WORK_REPORT_CUSTOM_KEYS: readonly WorkReportCustomKey[] = ['custom_text_1', 'custom_text_2', 'custom_text_3']

export function enabledWorkReportCustomFields(definitions?: WorkReportCustomFields | null) {
  return WORK_REPORT_CUSTOM_KEYS.flatMap(key => definitions?.[key]?.enabled
    ? [{ key, label: definitions[key]!.label }] : [])
}

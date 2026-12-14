import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { describe, expect, it } from 'vitest'
import Inputs from './WorkReportCustomFieldsInputs.vue'
import Values from './WorkReportCustomFieldsValues.vue'
import Settings from './WorkReportCustomFieldsSettings.vue'
import DisplaySettings from './WorkReportDisplaySettings.vue'
import type { WorkReportItem } from '@/api/invoices'

const definitions = {
  custom_text_1: { enabled: true, label: 'Číslo úkolu' },
  custom_text_2: { enabled: false, label: 'Vypnuté pole' },
}
const item: WorkReportItem = { id: 21, description: 'Syntetická práce', hours: 1, rate: 1000, order_index: 0, custom_text_1: 'Úkol 42', custom_text_2: 'Uložená hodnota' }
function options() {
  return { global: { plugins: [createI18n({ legacy: false, locale: 'cs', missingWarn: false, fallbackWarn: false, messages: { cs: {
    workReportCustomFields: { disabled: 'pole je vypnuté', show_recipient: 'Zobrazit odběrateli: {label}' },
  } } })] } }
}

describe('Vlastní pole výkazu', () => {
  it('bez definic nepřidává editoru žádné ovladače', () => {
    expect(mount(Inputs, { ...options(), props: { modelValue: item } }).find('input').exists()).toBe(false)
  })

  it('ukazuje pouze zapnuté pole a při změně zachová id i vypnutou hodnotu', async () => {
    const wrapper = mount(Inputs, { ...options(), props: { modelValue: item, definitions } })
    expect(wrapper.findAll('input')).toHaveLength(1)
    const input = wrapper.get('input')
    expect(input.attributes('maxlength')).toBe('255')
    expect(input.attributes('placeholder')).toBe('Číslo úkolu')
    await input.setValue('Žluťoučký úkol 😀')
    expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([{ ...item, custom_text_1: 'Žluťoučký úkol 😀' }])
  })

  it('interní detail ukazuje i vypnuté uložené pole', () => {
    const wrapper = mount(Values, { ...options(), props: { item, definitions } })
    expect(wrapper.text()).toContain('Vypnuté pole: Uložená hodnota')
    expect(wrapper.text()).toContain('pole je vypnuté')
  })

  it('veřejný výstup vyžaduje současně zapnutí a viditelnost', async () => {
    const wrapper = mount(Values, { ...options(), props: { item, definitions, recipient: true, options: { custom_text_1: true, custom_text_2: true } } })
    expect(wrapper.text()).toContain('Číslo úkolu: Úkol 42')
    expect(wrapper.text()).not.toContain('Uložená hodnota')
    await wrapper.setProps({ options: { custom_text_1: false } })
    expect(wrapper.find('[data-test="work-report-custom-values"]').exists()).toBe(false)
  })

  it('popisky a hodnoty jsou čistý text, bez HTML nebo vyhodnocení Twig', () => {
    const sentinel = '<img src=x onerror=alert(1)> {{7*7}}'
    const defs = { custom_text_1: { enabled: true, label: sentinel } }
    const wrapper = mount(Values, { ...options(), props: { item: { custom_text_1: sentinel }, definitions: defs, recipient: true, options: { custom_text_1: true } } })
    expect(wrapper.find('img').exists()).toBe(false)
    expect(wrapper.text()).toContain(sentinel)
    expect(wrapper.html()).toContain('&lt;img')
    const inputs = mount(Inputs, { ...options(), props: { modelValue: { ...item, custom_text_1: sentinel }, definitions: defs } })
    expect(inputs.get<HTMLInputElement>('input').element.value).toBe(sentinel)
    expect(inputs.find('img').exists()).toBe(false)
  })

  it('definice mají tři stabilní klíče, názvy do 60 znaků a povinný název při zapnutí', async () => {
    const wrapper = mount(Settings, { ...options(), props: { modelValue: null } })
    expect(wrapper.findAll('input[type="checkbox"]')).toHaveLength(3)
    await wrapper.get('[data-test="custom-field-enable-custom_text_1"]').setValue(true)
    const value = wrapper.emitted('update:modelValue')?.[0]?.[0]
    expect(value).toEqual({ custom_text_1: { enabled: true, label: '' } })
    await wrapper.setProps({ modelValue: value })
    const input = wrapper.get('[data-test="custom-field-label-custom_text_1"]')
    expect(input.attributes('maxlength')).toBe('60')
    expect(input.attributes('required')).toBeDefined()
    await input.setValue('Číslo úkolu')
    expect(wrapper.emitted('update:modelValue')?.[1]?.[0]).toEqual({ custom_text_1: { enabled: true, label: 'Číslo úkolu' } })
  })

  it('viditelnost nabízí pouze zapnutá pole a ve výchozím stavu je zakázaná', async () => {
    const wrapper = mount(DisplaySettings, { ...options(), props: { definitions } })
    expect(wrapper.get<HTMLInputElement>('[data-test="work-report-column-custom_text_1"]').element.checked).toBe(false)
    expect(wrapper.find('[data-test="work-report-column-custom_text_2"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Zobrazit odběrateli: Číslo úkolu')
    await wrapper.get('[data-test="work-report-column-custom_text_1"]').setValue(true)
    expect(wrapper.emitted('update:modelValue')?.[0]?.[0]?.custom_text_1).toBe(true)
  })
})

import { afterEach, describe, expect, it } from 'vitest'

import { mount, type VueWrapper } from '@vue/test-utils'

import FormField from './FormField.vue'
import InfoTip from './InfoTip.vue'

/**
 * Help texts sit behind an "i" (ADR-0046). What matters: the text is not on the page until asked
 * for, a click or tap shows it, and a field's hint still reaches a screen reader.
 */
describe('InfoTip', () => {
  let wrapper: VueWrapper | undefined

  afterEach(() => {
    wrapper?.unmount()
    document.body.innerHTML = ''
  })

  it('keeps the text hidden until the "i" is pressed', async () => {
    wrapper = mount(InfoTip, { slots: { default: 'Erklärung' }, attachTo: document.body })

    expect(document.body.textContent).not.toContain('Erklärung')

    await wrapper.get('button').trigger('click')
    await new Promise((resolve) => setTimeout(resolve, 0))

    expect(document.body.textContent).toContain('Erklärung')
  })

  it('carries a generic label, so it never collides with a field label', () => {
    wrapper = mount(InfoTip, { slots: { default: 'x' } })

    expect(wrapper.get('button').attributes('aria-label')).toBe('Hinweis anzeigen')
  })

  it('leaves a field hint readable to assistive technology', () => {
    wrapper = mount(FormField, {
      props: { id: 'code', label: 'Code', modelValue: '', hint: 'Sechs Ziffern.' },
    })

    const input = wrapper.get('input')
    const describedBy = input.attributes('aria-describedby')

    expect(describedBy).toBe('code-hint')
    expect(wrapper.get(`#${describedBy}`).text()).toBe('Sechs Ziffern.')
  })
})

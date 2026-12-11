import type { Component } from 'vue'

import { ApiError, type Problem } from '@/api/problem'

/**
 * What the admin list specs share: a server refusal, and stubs that render the pieces a headless
 * test cannot open (dialogs and menus live behind pointer events and portals).
 */
export function refusal(status: number, detail: string): ApiError {
  const problem: Problem = {
    type: 'about:blank',
    title: 'Refused',
    status,
    detail,
    requestId: 'req-1',
  }
  return new ApiError(problem, new Response(null, { status }))
}

// The ui/dialog barrel exports reka-ui's DialogRoot as `Dialog`, so that is the name to stub.
const DialogStub: Component = {
  name: 'DialogRoot',
  props: { open: { type: Boolean, default: false } },
  template: '<div v-if="open" data-testid="dialog"><slot /></div>',
}
const slotStub = (name: string): Component => ({ name, template: '<div><slot /></div>' })
const MenuItemStub: Component = {
  name: 'DropdownMenuItem',
  emits: ['select'],
  template: '<button type="button" @click="$emit(\'select\')"><slot /></button>',
}

export const stubs = {
  DialogRoot: DialogStub,
  DialogContent: slotStub('DialogContent'),
  DialogHeader: slotStub('DialogHeader'),
  DialogTitle: slotStub('DialogTitle'),
  DialogDescription: slotStub('DialogDescription'),
  DialogFooter: slotStub('DialogFooter'),
  DropdownMenuRoot: slotStub('DropdownMenuRoot'),
  DropdownMenuTrigger: slotStub('DropdownMenuTrigger'),
  DropdownMenuContent: slotStub('DropdownMenuContent'),
  DropdownMenuSeparator: slotStub('DropdownMenuSeparator'),
  DropdownMenuItem: MenuItemStub,
}

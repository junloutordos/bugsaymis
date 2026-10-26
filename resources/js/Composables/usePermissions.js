import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'

/**
 * Permission-first access checks for Vue pages.
 *
 * Pages must ask "can the user do X?" — never "does the user hold role Y?".
 * Roles are additive and overlap (a person can be Division Chief + FAD Chief +
 * GSU Head + Staff at once), so role-name checks and negative role checks
 * (`role !== 'Staff'`) break for multi-role users. Request modules also receive
 * a server-computed `can` prop; prefer that for workflow-specific decisions.
 */
export function usePermissions() {
  const page = usePage()

  const user = computed(() => page.props.auth?.user ?? null)
  const permissions = computed(() => new Set(user.value?.permissions ?? []))

  /** True if the user has ANY of the given permissions. */
  const can = (...perms) => perms.flat().some((p) => permissions.value.has(p))
  /** True if the user has ALL of the given permissions. */
  const canAll = (...perms) => perms.flat().every((p) => permissions.value.has(p))

  const userId = computed(() => user.value?.id ?? null)
  const isOwner = (record, key = 'requestor_id') => userId.value !== null && record?.[key] === userId.value

  /** Display-only: the user's headline role and all role names. */
  const primaryRoleName = computed(() => user.value?.role?.name ?? '')
  const roleNames = computed(() => user.value?.roleNames ?? [])

  return { user, userId, can, canAll, isOwner, primaryRoleName, roleNames }
}

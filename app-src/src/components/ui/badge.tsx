import type { ComponentProps } from 'react'

import { cn } from '../../lib/cn'

const variants = {
  default: 'border-transparent bg-brand-tint text-brand',
  success: 'border-transparent bg-success/10 text-success-foreground',
  warning: 'border-transparent bg-warning/10 text-warning-foreground',
  destructive: 'border-transparent bg-destructive/10 text-destructive',
  muted: 'border-transparent bg-muted text-muted-foreground',
} as const

export interface BadgeProps extends ComponentProps<'span'> {
  variant?: keyof typeof variants
}

export function Badge({ className, variant = 'default', ...props }: BadgeProps) {
  return (
    <span
      className={cn(
        'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium',
        variants[variant],
        className,
      )}
      {...props}
    />
  )
}

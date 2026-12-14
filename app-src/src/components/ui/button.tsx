import type { ComponentProps } from 'react'

import { cn } from '../../lib/cn'

const variants = {
  primary: 'bg-primary text-primary-foreground shadow-sm hover:opacity-90 active:opacity-80',
  secondary: 'bg-secondary text-secondary-foreground border border-border hover:bg-muted',
  ghost: 'bg-transparent text-foreground hover:bg-muted',
  outline: 'border border-border bg-transparent text-foreground hover:bg-muted',
  destructive: 'bg-destructive text-destructive-foreground hover:opacity-90',
} as const

const sizes = {
  sm: 'min-h-11 px-3 py-2 text-xs',
  md: 'min-h-11 px-4 text-sm',
  lg: 'h-12 px-5 text-base',
  icon: 'size-11',
} as const

export interface ButtonProps extends ComponentProps<'button'> {
  variant?: keyof typeof variants
  size?: keyof typeof sizes
}

export function Button({
  className,
  variant = 'primary',
  size = 'md',
  type = 'button',
  ...props
}: ButtonProps) {
  return (
    <button
      type={type}
      className={cn(
        'inline-flex shrink-0 items-center justify-center gap-2 rounded-xl font-medium transition-colors disabled:pointer-events-none disabled:opacity-50',
        variants[variant],
        sizes[size],
        className,
      )}
      {...props}
    />
  )
}

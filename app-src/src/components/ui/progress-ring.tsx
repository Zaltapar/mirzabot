import type { ReactNode } from 'react'

import { cn } from '../../lib/cn'

interface ProgressRingProps {
  /** 0-100; values outside the range are clamped. */
  percent: number
  size?: number
  strokeWidth?: number
  className?: string
  label?: ReactNode
}

/** Small SVG donut used for the traffic summary; no chart dependency. */
export function ProgressRing({
  percent,
  size = 72,
  strokeWidth = 7,
  className,
  label,
}: ProgressRingProps) {
  const clamped = Math.max(0, Math.min(100, Number.isFinite(percent) ? percent : 0))
  const radius = (size - strokeWidth) / 2
  const circumference = 2 * Math.PI * radius
  const offset = circumference * (1 - clamped / 100)

  return (
    <div
      className={cn('relative inline-flex shrink-0 items-center justify-center', className)}
      style={{ width: size, height: size }}
      role="img"
      aria-label={label ? undefined : `${Math.round(clamped)}%`}
    >
      <svg width={size} height={size} viewBox={`0 0 ${size} ${size}`} className="-rotate-90">
        <circle
          cx={size / 2}
          cy={size / 2}
          r={radius}
          fill="none"
          strokeWidth={strokeWidth}
          className="stroke-muted"
        />
        <circle
          cx={size / 2}
          cy={size / 2}
          r={radius}
          fill="none"
          strokeWidth={strokeWidth}
          strokeLinecap="round"
          strokeDasharray={circumference}
          strokeDashoffset={offset}
          className="stroke-primary transition-[stroke-dashoffset] duration-500"
        />
      </svg>
      <div className="absolute inset-0 flex flex-col items-center justify-center text-center">
        {label ?? <span className="text-sm font-bold tabular-nums">{Math.round(clamped)}%</span>}
      </div>
    </div>
  )
}

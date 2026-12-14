import type { SVGProps } from 'react'

export type ZLoopMotifVariant = 'mark' | 'empty' | 'success'

interface ZLoopMotifProps extends Omit<SVGProps<SVGSVGElement>, 'width' | 'height'> {
  /** Rendered edge length in px. */
  size?: number
  variant: ZLoopMotifVariant
}

/** Fixed graphic fills (both themes). */
const KEYLINE = '#1C1B20'
const ORANGE = '#F19012'
const YELLOW_MARK = '#F5E303'

const RIBBON = 5.6
const KEYLINE_WIDTH = RIBBON + 1.8

/**
 * Outer loop ribbons (traced from the 320px @zaltivpn avatar, scaled /5 to the
 * 64-unit viewBox: content spans roughly x3-59, y9-53 of the source):
 * - yellow top/left arc ending under LOOP_TIP; its start cap splices along the
 *   orange arc's end tangent on the left (no dangling joint blob)
 * - orange arc = bottom band continuing up the right side into an open hook
 *   whose knob (start cap ~(49,34)) curls up/inward, leaving a real white gap
 *   below the yellow tip — the silhouette is open on the right, not closed
 * - LOOP_INNER: the orange strand inside the left counter (avatar x~9-16,
 *   y~27-36), drawn before the Z so the Z passes over it (weave)
 */
const LOOP_YELLOW =
  'M 8 39.5 C 6.6 30, 7.6 20, 15.5 13.2 C 26 9.3, 43 9.8, 51 13.5 C 52.8 15.2, 54.8 17.6, 57.2 20.2'
const LOOP_ORANGE =
  'M 49 34 C 48.8 29.8, 51 27.8, 53.8 28.2 C 57 28.7, 58.6 32, 58.2 36.5 C 57.8 42, 54.5 46.5, 48.5 48.5 C 40 51, 24 50.5, 15.5 47.5 C 10.5 45.3, 8.2 40.5, 8.8 35.2'
const LOOP_INNER = 'M 9 26 C 12 29, 14.5 32.5, 15.8 36'

/**
 * Pointed tip terminating the yellow top arc (avatar: the arc tapers to a
 * point at ~(57,20) heading south-east). A filled wedge drawn UNDER the arc:
 * its base sits ~3 units back along the tangent, so the arc's own stroke
 * covers the base chord and cap, leaving only the wedge's tapered point
 * emerging past the arc end — no detached arrowhead, no chord line.
 */
const LOOP_TIP = 'M 52.1 20.9 L 58.3 15.1 L 60.3 23.6 Z'

/**
 * Central Z ribbon (avatar measures: top bar centre y~18 from x20 to x45,
 * diagonal to bottom bar centre y~39.5 from x19 to x44). The avatar fill is a
 * NW→SE gradient, so every Z member is two-tone along its length: yellow on
 * the north-west long edge, orange on the south-east long edge, and the
 * bottom bar mostly orange past x~27. Reproduced flat: the whole Z in orange
 * offset (+2.2,+2.2) drawn first peeks out along the SE edges once the yellow
 * Z (with its keyline) is painted over it; Z_BOTTOM_ORANGE repaints the
 * bottom bar's orange field.
 */
const Z_YELLOW = 'M 21 18.5 H 44.5 L 25.5 39.5 H 43'
const Z_ORANGE_OFFSET = 'M 23.2 20.7 H 46.7 L 27.7 41.7 H 45.2'
const Z_BOTTOM_ORANGE = 'M 27.5 39.5 H 43'

const SPARKLE_RATIO = 0.28

function sparklePath(cx: number, cy: number, r: number): string {
  const inner = r * SPARKLE_RATIO
  return [
    `M ${cx} ${cy - r}`,
    `L ${cx + inner} ${cy - inner}`,
    `L ${cx + r} ${cy}`,
    `L ${cx + inner} ${cy + inner}`,
    `L ${cx} ${cy + r}`,
    `L ${cx - inner} ${cy + inner}`,
    `L ${cx - r} ${cy}`,
    `L ${cx - inner} ${cy - inner}`,
    'Z',
  ].join(' ')
}

function boltPath(cx: number, cy: number): string {
  return [
    `M ${cx + 2.1} ${cy - 5.2}`,
    `L ${cx - 3.4} ${cy + 0.8}`,
    `L ${cx - 0.5} ${cy + 0.8}`,
    `L ${cx - 2.1} ${cy + 5.2}`,
    `L ${cx + 3.4} ${cy - 0.8}`,
    `L ${cx + 0.5} ${cy - 0.8}`,
    'Z',
  ].join(' ')
}

interface Accent {
  d: string
  fill: 'yellow' | 'orange'
}

/**
 * ZaltiVPN Z-loop motif, redrawn as flat stroke segments in a 64x64 viewBox
 * from the traced @zaltivpn avatar geometry (open right hook, pointed yellow
 * tip, inner left strand, longitudinal two-tone Z — see constants above).
 * Every ribbon segment carries a dark #1C1B20 keyline under-stroke so the
 * lemon segments stay visible on white (yellow on white is 1.32:1 without an
 * edge) and read on charcoal in dark theme. Segment layering (loop → inner
 * strand → Z) sells the over/under weave at the crossings.
 *
 * Variants: `mark` is the §8.1 trace under the owner fidelity gate, using the
 * fixed flat fills (#F5E303 / #F19012) in both themes. `empty`/`success` are
 * the O1 simplified motifs: they reuse the same retraced path set, resolve
 * the yellow segments through `var(--primary)` (orange and the dark keyline
 * stay fixed in both themes — never `var(--foreground)`, which would invert
 * to an off-white outline on charcoal) and add sparse sparkle accents;
 * `success` adds a bolt accent. The motif is decorative: wrappers set
 * `aria-hidden` (and `data-brand`).
 */
export function ZLoopMotif({ size = 32, variant, className, ...rest }: ZLoopMotifProps) {
  const yellow = variant === 'mark' ? YELLOW_MARK : 'var(--primary)'
  const yellowFill = { fill: yellow }
  const orangeFill = { fill: ORANGE }

  const accents: Accent[] =
    variant === 'mark'
      ? []
      : variant === 'empty'
        ? [
            { d: sparklePath(5.5, 5.5, 3.6), fill: 'yellow' },
            { d: sparklePath(59, 7.5, 3), fill: 'orange' },
            { d: sparklePath(58, 57, 3.4), fill: 'yellow' },
          ]
        : [
            { d: sparklePath(5.5, 5.5, 3.6), fill: 'yellow' },
            { d: sparklePath(59, 7.5, 3), fill: 'orange' },
            { d: boltPath(57, 56.5), fill: 'orange' },
          ]

  const ribbon = (d: string, stroke: string) => (
    <path
      d={d}
      fill="none"
      stroke={stroke}
      strokeWidth={stroke === KEYLINE ? KEYLINE_WIDTH : RIBBON}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
  )

  return (
    <svg
      {...rest}
      viewBox="0 0 64 64"
      width={size}
      height={size}
      className={className}
      fill="none"
    >
      {/* Outer loop: orange bottom band + open right hook first. The tip
          wedge and the inner left strand go under the yellow arc next (wedge
          point emerges past the arc end; strand emerges from under the yellow
          band and is tucked behind the Z — weave). The yellow arc splices
          over the orange arc along the left tangent. */}
      {ribbon(LOOP_ORANGE, KEYLINE)}
      {ribbon(LOOP_ORANGE, ORANGE)}
      <path
        d={LOOP_TIP}
        fill={yellow}
        stroke={KEYLINE}
        strokeWidth={1.3}
        strokeLinejoin="round"
      />
      {ribbon(LOOP_INNER, KEYLINE)}
      {ribbon(LOOP_INNER, ORANGE)}
      {ribbon(LOOP_YELLOW, KEYLINE)}
      {ribbon(LOOP_YELLOW, yellow)}
      {/* Z over the loop: SE-offset orange underlay peeking along the
          south-east long edges, then the yellow Z with its keyline. */}
      {ribbon(Z_ORANGE_OFFSET, KEYLINE)}
      {ribbon(Z_ORANGE_OFFSET, ORANGE)}
      {ribbon(Z_YELLOW, KEYLINE)}
      {ribbon(Z_YELLOW, yellow)}
      {ribbon(Z_BOTTOM_ORANGE, ORANGE)}
      {accents.map((accent, index) => (
        <path
          key={index}
          d={accent.d}
          stroke={KEYLINE}
          strokeWidth={0.7}
          strokeLinejoin="round"
          {...(accent.fill === 'yellow' ? yellowFill : orangeFill)}
        />
      ))}
    </svg>
  )
}

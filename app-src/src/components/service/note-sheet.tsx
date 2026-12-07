import { useState } from 'react'

import { useI18n } from '../../lib/i18n'
import { Button } from '../ui/button'
import { Label, Textarea } from '../ui/input'
import { Sheet } from '../ui/sheet'

interface NoteSheetProps {
  initialNote: string
  pending: boolean
  onClose: () => void
  onSave: (note: string) => void
}

export function NoteSheet({ initialNote, pending, onClose, onSave }: NoteSheetProps) {
  const { t } = useI18n()
  const [note, setNote] = useState(initialNote.slice(0, 300))

  return (
    <Sheet
      open
      onClose={onClose}
      canClose={!pending}
      title={t('service.editNote')}
      footer={
        <div className="flex gap-2">
          <Button variant="outline" className="flex-1" onClick={onClose} disabled={pending}>
            {t('common.cancel')}
          </Button>
          <Button className="flex-1" onClick={() => onSave(note)} disabled={pending}>
            {t('common.save')}
          </Button>
        </div>
      }
    >
      <div className="space-y-1.5">
        <Label htmlFor="service-note">{t('service.note')}</Label>
        <Textarea
          id="service-note"
          value={note}
          onChange={(event) => setNote(event.target.value)}
          placeholder={t('service.notePlaceholder')}
          maxLength={300}
          autoFocus
        />
        <p className="text-end text-[10px] text-muted-foreground" dir="ltr">
          {note.length}/300
        </p>
      </div>
    </Sheet>
  )
}

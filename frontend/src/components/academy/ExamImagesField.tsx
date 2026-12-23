import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ImagePlus, X } from 'lucide-react';
import { uploadsApi } from '@/api/uploads.api';
import { extractErrorMessage } from '@/api/errors';
import { useToast } from '@/hooks/useToast';

export const EXAM_MAX_IMAGES = 5;

interface ExamImagesFieldProps {
  images: string[];
  onChange: (images: string[]) => void;
  /** Bouton réduit à une icône (réponses). */
  compact?: boolean;
}

/** Images d'une question ou d'une réponse d'examen (réunion du 23/12). */
export function ExamImagesField({ images, onChange, compact = false }: ExamImagesFieldProps) {
  const { t } = useTranslation();
  const { showToast } = useToast();
  const [isUploading, setIsUploading] = useState(false);
  const full = images.length >= EXAM_MAX_IMAGES;

  async function handleFiles(files: FileList | null) {
    if (!files || files.length === 0) return;
    const room = EXAM_MAX_IMAGES - images.length;
    const selected = Array.from(files).slice(0, room);
    if (files.length > room) {
      showToast(t('examsPage.imagesMax', { max: EXAM_MAX_IMAGES }), 'error');
    }
    setIsUploading(true);
    const uploaded: string[] = [];
    try {
      for (const file of selected) {
        const result = await uploadsApi.upload(file);
        uploaded.push(result.url);
      }
    } catch (error) {
      showToast(extractErrorMessage(error, t('academy.uploadFailed')), 'error');
    } finally {
      if (uploaded.length > 0) onChange([...images, ...uploaded]);
      setIsUploading(false);
    }
  }

  return (
    <div className="flex flex-wrap items-center gap-2">
      {images.map((url, index) => (
        <div
          key={`${url}-${index}`}
          className="relative h-14 w-20 overflow-hidden rounded-lg border border-gray-200 dark:border-gray-700"
        >
          <img src={url} alt="" className="h-full w-full object-cover" />
          <button
            type="button"
            onClick={() => onChange(images.filter((_, i) => i !== index))}
            className="absolute right-0.5 top-0.5 rounded bg-gray-900/70 p-0.5 text-white hover:bg-gray-900"
            aria-label={t('examsPage.removeImage')}
            title={t('examsPage.removeImage')}
          >
            <X className="h-3 w-3" />
          </button>
        </div>
      ))}
      {!full && (
        <label
          className={`flex cursor-pointer items-center gap-1.5 rounded-lg border border-dashed border-gray-300 text-xs text-gray-500 hover:border-brand-500 hover:text-brand-600 dark:border-gray-700 dark:text-gray-400 ${
            compact ? 'h-[42px] px-2.5' : 'px-3 py-2'
          } ${isUploading ? 'pointer-events-none opacity-60' : ''}`}
          title={t('examsPage.addImage')}
        >
          <ImagePlus className="h-4 w-4" />
          {!compact && (isUploading ? t('academy.uploading') : t('examsPage.addImage'))}
          <input
            type="file"
            accept="image/jpeg,image/png,image/gif,image/webp"
            multiple
            className="hidden"
            disabled={isUploading}
            aria-label={t('examsPage.addImage')}
            onChange={(event) => {
              void handleFiles(event.target.files);
              event.target.value = '';
            }}
          />
        </label>
      )}
    </div>
  );
}

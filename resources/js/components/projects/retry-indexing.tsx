import { router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { useTranslations } from '@/hooks/use-translations';
import { ImportError, request } from '@/lib/folder-import';

export type IndexingRetry = {
    url: string;
    revision_id: number;
    run_id: number;
};

export default function RetryIndexing({ retry }: { retry: IndexingRetry }) {
    const { t } = useTranslations();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const submitting = useRef(false);

    function finish() {
        submitting.current = false;
        setBusy(false);
    }

    async function start() {
        if (submitting.current) {
            return;
        }

        submitting.current = true;
        setBusy(true);
        setError('');

        try {
            await request(
                retry.url,
                'POST',
                JSON.stringify({
                    revision_id: retry.revision_id,
                    run_id: retry.run_id,
                }),
            );
            router.reload({ onFinish: finish });
        } catch (failure) {
            setError(
                failure instanceof ImportError && failure.detail
                    ? failure.detail
                    : t('projects.scan.retry_dispatch_failed'),
            );

            if (failure instanceof ImportError && failure.code === '503') {
                router.reload({ onFinish: finish });
            } else {
                finish();
            }
        }
    }

    return (
        <div className="space-y-2">
            <Button
                type="button"
                variant="outline"
                disabled={busy}
                onClick={start}
            >
                {t(
                    busy
                        ? 'projects.scan.retry_requesting'
                        : 'projects.scan.retry_action',
                )}
            </Button>
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
        </div>
    );
}

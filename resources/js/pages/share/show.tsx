import { Head } from '@inertiajs/react';
import { Download } from 'lucide-react';

import { CategoryBadges, type CategoryTag } from '@/components/files/category-badges';
import { PreviewAction } from '@/components/preview-action';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import AuthLayout from '@/layouts/auth-layout';
import { formatBytes } from '@/lib/format-bytes';

interface ShareShowProps {
    status: 'active' | 'expired' | 'limit_reached' | 'not_found';
    file?: {
        original_name: string;
        size: number;
        mime_type: string;
        categories: CategoryTag[];
    };
    /**
     * Null unless this link actually offers a preview — the server has
     * already weighed the setting, the file's type and whether the link
     * carries a download limit, so this page never re-derives any of them.
     */
    preview_url?: string | null;
    download_url?: string;
}

export default function ShareShow({ status, file, preview_url, download_url }: ShareShowProps) {
    const { t } = useTranslation();

    if (status !== 'active' || !file || !download_url) {
        const description =
            status === 'expired'
                ? t('This link has expired.')
                : status === 'limit_reached'
                  ? t('This link has reached its download limit.')
                  : t("This link doesn't exist or has been revoked.");

        return (
            <AuthLayout title={t('Link unavailable')} description={description}>
                <Head title={t('Link unavailable')} />
            </AuthLayout>
        );
    }

    return (
        <AuthLayout title={file.original_name} description={formatBytes(file.size)}>
            <Head title={file.original_name} />

            <CategoryBadges categories={file.categories} className="mb-4 justify-center" />

            <div className="flex flex-col gap-2">
                <Button asChild className="w-full">
                    <a href={download_url}>
                        <Download className="size-4" /> {t('Download')}
                    </a>
                </Button>

                {/* Renders nothing when there is no preview on offer, so
                    the download stays the only button on a link that does
                    not have one. */}
                <PreviewAction
                    previewUrl={preview_url ?? null}
                    mimeType={file.mime_type}
                    fileName={file.original_name}
                    size="default"
                    className="w-full"
                />
            </div>
        </AuthLayout>
    );
}

import { useEffect, useState } from "react";
import { adminFetch } from "@/lib/adminAuth";
import { apiRequest } from "@/lib/queryClient";
import { Button } from "@/components/ui/button";
import { useToast } from "@/hooks/use-toast";

export default function ReceiptAttachment({ url, admin = false, previewClassName }: {
  url: string;
  admin?: boolean;
  previewClassName?: string;
}) {
  const isProtected = url.startsWith("/api/private-uploads/");
  const [file, setFile] = useState<{ source: string; url: string; mime: string }>();
  const [isLoading, setIsLoading] = useState(false);
  const { toast } = useToast();

  useEffect(() => {
    if (!isProtected || !previewClassName) return;
    const controller = new AbortController();
    let objectUrl: string | undefined;
    const load = async () => {
      const response = admin ? await adminFetch(url, { signal: controller.signal }) : await apiRequest("GET", url);
      if (!response.ok) return;
      const blob = await response.blob();
      if (controller.signal.aborted) return;
      objectUrl = URL.createObjectURL(blob);
      setFile({ source: url, url: objectUrl, mime: blob.type });
    };
    void load().catch(() => {});
    return () => {
      controller.abort();
      if (objectUrl) URL.revokeObjectURL(objectUrl);
    };
  }, [admin, isProtected, previewClassName, url]);

  const download = async () => {
    setIsLoading(true);
    try {
      const response = admin ? await adminFetch(url) : await apiRequest("GET", url);
      if (!response.ok) throw new Error("Receipt unavailable");
      const blobUrl = URL.createObjectURL(await response.blob());
      const link = document.createElement("a");
      link.href = blobUrl;
      link.download = `receipt.${url.replace(/\/file$/, "").split(".").at(-1)}`;
      link.click();
      setTimeout(() => URL.revokeObjectURL(blobUrl), 1000);
    } catch {
      toast({ title: "تعذّر تحميل الإيصال", variant: "destructive" });
    } finally {
      setIsLoading(false);
    }
  };

  const preview = file?.source === url && file.mime.startsWith("image/") ? file.url : undefined;
  if (!isProtected) {
    return <a href={url} target="_blank" rel="noopener noreferrer" className="text-sm underline">
      {previewClassName ? <img src={url} alt="إيصال التحويل" className={previewClassName} /> : "الإيصال"}
    </a>;
  }
  return <div className="space-y-2">
    {previewClassName && preview && <img src={preview} alt="إيصال التحويل" className={previewClassName} />}
    <Button type="button" size="sm" variant="outline" disabled={isLoading} onClick={download}>تحميل الإيصال</Button>
  </div>;
}

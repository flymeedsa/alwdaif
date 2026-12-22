import { Building2 } from "lucide-react";
import { toDisplayUrl } from "@/lib/mediaUrl";
import { cn } from "@/lib/utils";

export default function OrganizationLogo({ logo, name, className }: {
  logo?: string | null;
  name: string;
  className?: string;
}) {
  const src = toDisplayUrl(logo);
  return (
    <div className={cn("grid size-16 shrink-0 place-items-center rounded-2xl border border-border bg-card p-2", className)}>
      {src ? (
        <img src={src} alt={name} className="size-full min-h-0 min-w-0 object-contain" />
      ) : (
        <Building2 aria-hidden="true" className="size-2/3 text-muted-foreground" />
      )}
    </div>
  );
}

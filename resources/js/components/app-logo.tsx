import { cn } from '@/lib/utils';

interface AppLogoProps {
    className?: string;
}

export default function AppLogo({ className }: AppLogoProps) {
    return (
        <svg
            xmlns="http://www.w3.org/2000/svg"
            viewBox="0 0 184 56"
            role="img"
            aria-label="PPDS"
            className={cn('block h-8 w-auto', className)}
        >
            <title>PPDS</title>
            <rect x="4" y="4" width="48" height="48" rx="14" className="fill-primary" />
            <path
                d="M25 13h6v11h11v6H31v11h-6V30H14v-6h11V13Z"
                className="fill-primary-foreground"
            />
            <text
                x="64"
                y="38"
                fontFamily="Arial, Helvetica, sans-serif"
                fontSize="28"
                fontWeight="700"
                letterSpacing=".4"
                className="fill-foreground"
            >
                PPDS
            </text>
        </svg>
    );
}

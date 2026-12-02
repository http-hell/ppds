import { SVGProps } from 'react';

export default function AppLogoIcon(props: SVGProps<SVGSVGElement>) {
    return (
        <svg
            xmlns="http://www.w3.org/2000/svg"
            viewBox="0 0 48 48"
            role="img"
            aria-label="PPDS"
            className="block size-8"
            {...props}
        >
            <rect x="2" y="2" width="44" height="44" rx="12" className="fill-primary" />
            <path
                d="M21 10h6v11h11v6H27v11h-6V27H10v-6h11V10Z"
                className="fill-primary-foreground"
            />
        </svg>
    );
}

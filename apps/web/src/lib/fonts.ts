import { JetBrains_Mono, Libre_Franklin, Lora, Nunito, Plus_Jakarta_Sans } from 'next/font/google';

const jakarta = Plus_Jakarta_Sans({ subsets: ['latin'], variable: '--font-jakarta', weight: ['400', '500', '600'], display: 'swap' });
const franklin = Libre_Franklin({ subsets: ['latin'], variable: '--font-franklin', display: 'swap', preload: false });
const nunito = Nunito({ subsets: ['latin'], variable: '--font-nunito', display: 'swap', preload: false });
const lora = Lora({ subsets: ['latin'], variable: '--font-lora', display: 'swap', preload: false });
const mono = JetBrains_Mono({ subsets: ['latin'], variable: '--font-mono', display: 'swap' });

export const fontClasses = [jakarta, franklin, nunito, lora, mono].map((font) => font.variable).join(' ');

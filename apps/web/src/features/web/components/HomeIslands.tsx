'use client';

import dynamic from 'next/dynamic';

export const FeatureShowcase = dynamic(() => import('./FeatureShowcase'));
export const RubroTabs = dynamic(() => import('./RubroTabs'));
export const PricingPlans = dynamic(() => import('./PricingPlans'));
export const ContactForm = dynamic(() => import('./ContactForm'));
export const VideoChapters = dynamic(() => import('./SiteVideo').then((mod) => mod.VideoChapters));

        @page { margin: 28px 34px 46px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10.5px; color: #1f2937; }
        .header { background: {{ $color }}; color: {{ $document['on_color'] }}; padding: 14px 18px; }
        .header .kicker { font-size: 8px; letter-spacing: 1.5px; text-transform: uppercase; opacity: .85; }
        .header h1 { font-size: 17px; margin: 3px 0 2px; }
        .header .company { font-size: 10px; opacity: .9; }
        .badge { float: right; border: 1px solid {{ $document['on_color'] }}; padding: 3px 8px; font-size: 9px; text-transform: uppercase; letter-spacing: 1px; }
        table.meta { width: 100%; border-collapse: collapse; background: #f8fafc; border-bottom: 1px solid #e2e8f0; }
        table.meta td { width: 33%; padding: 8px 18px; vertical-align: top; }
        .label { font-size: 7.5px; font-weight: bold; text-transform: uppercase; letter-spacing: .8px; color: #94a3b8; }
        .value { font-size: 10.5px; font-weight: bold; color: #1e293b; }
        .fields { padding: 14px 18px 0; }
        .field { margin-bottom: 11px; page-break-inside: avoid; }
        .field .name { font-size: 9px; font-weight: bold; color: #475569; margin-bottom: 3px; }
        .field .answer { border: 1px solid #e2e8f0; background: #ffffff; padding: 6px 9px; min-height: 12px; }
        .multiline { white-space: pre-line; }
        .empty { color: #94a3b8; font-style: italic; }
        .chip { display: inline-block; border: 1px solid #cbd5e1; padding: 2px 7px; margin: 0 4px 3px 0; font-size: 9.5px; }
        .box { margin: 6px 18px 0; border: 1px solid #e2e8f0; background: #f8fafc; padding: 10px 12px; page-break-inside: avoid; }
        .box h2 { font-size: 8px; text-transform: uppercase; letter-spacing: .8px; color: #64748b; margin: 0 0 6px; }
        .note { border-top: 1px solid #e2e8f0; padding: 6px 0; }
        .note:first-of-type { border-top: 0; }
        .small { font-size: 8.5px; color: #64748b; }
        table.sign { width: 100%; margin-top: 24px; border-collapse: collapse; page-break-inside: avoid; }
        table.sign td { width: 50%; padding: 0 28px; text-align: center; vertical-align: top; }
        .line { border-top: 1px solid #475569; padding-top: 4px; font-size: 9px; color: #475569; }
        .footer { position: fixed; bottom: -34px; left: 0; right: 70px; font-size: 8px; color: #94a3b8; text-align: left; }
        .footer .brand { color: #64748b; }
        .logo { float: left; background: #ffffff; padding: 5px 8px; margin-right: 12px; }
        .logo img { max-height: 38px; max-width: 120px; }
        .signature img { max-height: 60px; max-width: 170px; }
        .signature { height: 64px; }
        .draft { color: #b45309; border: 1px solid #f59e0b; background: #fffbeb; padding: 6px 10px; margin: 10px 18px 0; font-size: 9.5px; }

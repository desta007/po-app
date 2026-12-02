<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    @php
        $isHtml = isset($is_html) && $is_html;
        $bankInfo = $organization->settings['bank_info'] ?? null;
        $hasBank = $bankInfo && ! empty($bankInfo['bank_name']);
        $rp = fn ($v) => 'Rp '.number_format((float) $v, 0, ',', '.');
        $footerParts = array_values(array_filter([
            $organization->phone,
            $organization->address ? preg_replace('/\s+/', ' ', $organization->address) : null,
        ]));
    @endphp
    <style>
        /* Margin bawah halaman menyisakan ruang untuk bar footer merah (fixed). */
        @page { size: A4; margin: 16mm 0 30mm 0; }
        /* Jangan reset margin <html>: di DomPDF itu menimpa margin @page. */
        body {
            font-family: 'DejaVu Sans', 'Poppins', 'Helvetica', sans-serif;
            font-size: 11px;
            color: #111;
            line-height: 1.4;
            margin: 0;
            padding: 0;
        }
        .page { padding: 0 20mm; }

        /* Header */
        .header { display: table; width: 100%; }
        .header-left, .header-right { display: table-cell; vertical-align: middle; }
        .header-right { text-align: right; }
        .title { font-size: 40px; font-weight: bold; letter-spacing: 0.5px; color: #000; line-height: 1.1; }
        .brand { display: inline-table; }
        .brand-logo, .brand-name { display: table-cell; vertical-align: middle; }
        .brand-logo img { max-height: 48px; max-width: 70px; }
        .brand-logo { padding-right: 10px; }
        .brand-name {
            font-size: 14px; font-weight: bold; color: #000;
            text-transform: uppercase; line-height: 1.15; text-align: left; max-width: 160px;
        }
        .rule { border: 0; border-top: 1.5px solid #a00000; margin: 14px 0 22px 0; }

        /* Meta */
        .meta { font-size: 11.5px; line-height: 1.7; margin-bottom: 22px; }

        /* Dua kolom (pengirim / penerima, pembayaran / dibuat oleh) */
        .cols { display: table; width: 100%; }
        .col { display: table-cell; vertical-align: top; width: 50%; }
        .col-right { padding-left: 4%; }
        .label { font-size: 11px; font-weight: bold; text-transform: uppercase; margin-bottom: 6px; }
        .col-text { font-size: 11.5px; line-height: 1.65; }

        /* Tabel item */
        table.items { width: 100%; border-collapse: collapse; margin-top: 26px; }
        table.items th {
            background: #a00000; color: #fff; font-weight: bold; font-size: 11px;
            padding: 13px 10px; text-align: left;
            border-left: 1px solid #fff; border-right: 1px solid #fff;
        }
        table.items th:first-child { border-left: 1px solid #a00000; }
        table.items th:last-child { border-right: 1px solid #a00000; }
        table.items td {
            border: 1px solid #000; padding: 13px 10px; font-size: 11px; vertical-align: middle;
        }
        .r, table.items th.r { text-align: right; }
        .muted { font-size: 9.5px; color: #666; }
        .strike { font-size: 9.5px; color: #888; text-decoration: line-through; }

        /* Catatan + ringkasan */
        .bottom { display: table; width: 100%; margin-top: 18px; }
        .notes { display: table-cell; vertical-align: top; width: 55%; padding-right: 6%; }
        .summary-cell { display: table-cell; vertical-align: top; width: 39%; }
        table.summary { width: 100%; border-collapse: collapse; }
        table.summary td { border: 1px solid #000; padding: 12px 12px; font-size: 11px; }
        table.summary tr.total td { font-weight: bold; font-size: 12.5px; padding: 14px 12px; }

        .payment { margin-top: 40px; }

        /* Footer merah: fixed di dasar setiap halaman PDF */
        .footer {
            background: #a00000; color: #fff; text-align: center;
            font-size: 11.5px; letter-spacing: 0.3px; padding: 0 20mm;
        }
        .footer-inner { padding: 22px 0; }
        @if($isHtml)
        .footer { margin-top: 40px; }
        @else
        .footer { position: fixed; left: 0; right: 0; bottom: -28mm; height: 22mm; }
        .footer-inner { padding: 7.5mm 0 0 0; }
        @endif
    </style>
</head>
<body>
    @if(! $isHtml)
    <div class="footer"><div class="footer-inner">{{ $footerParts ? implode('  |  ', $footerParts) : $organization->name }}</div></div>
    @endif

    <div class="page">
        {{-- Header --}}
        <div class="header">
            <div class="header-left"><div class="title">INVOICE</div></div>
            <div class="header-right">
                <div class="brand">
                    @if($organization->logo_url)
                    <div class="brand-logo">
                        @if($isHtml)
                        <img src="{{ asset(str_replace('/storage/', 'storage/', $organization->logo_url)) }}" alt="Logo">
                        @else
                        <img src="{{ storage_path('app/public/' . str_replace('/storage/', '', $organization->logo_url)) }}" alt="Logo">
                        @endif
                    </div>
                    @endif
                    <div class="brand-name">{{ $organization->name }}</div>
                </div>
            </div>
        </div>
        <hr class="rule">

        {{-- Nomor & tanggal --}}
        <div class="meta">
            Nomor Invoice: #{{ $po->po_number }}<br>
            Tanggal Invoice: {{ $po->order_date->format('d/m/Y') }}
            @if($po->delivery_date)
            <br>Tanggal Kirim: {{ $po->delivery_date->format('d/m/Y') }}
            @endif
        </div>

        {{-- Pengirim / Penerima --}}
        <div class="cols">
            <div class="col">
                <div class="label">{{ $organization->name }}</div>
                <div class="col-text">
                    @if($organization->address){!! nl2br(e($organization->address)) !!}<br>@endif
                    @if($organization->phone){{ $organization->phone }}@endif
                </div>
            </div>
            <div class="col col-right">
                <div class="label">Ditagihkan Kepada</div>
                <div class="col-text">
                    {{ $customer->name ?? '-' }}<br>
                    @if($customer?->address){!! nl2br(e($customer->address)) !!}<br>@endif
                    @if($customer?->phone){{ $customer->phone }}<br>@endif
                    @if($customer?->email){{ $customer->email }}@endif
                </div>
            </div>
        </div>

        {{-- Item --}}
        <table class="items">
            <thead>
                <tr>
                    <th>Item &amp; Deskripsi</th>
                    <th class="r" style="width:22%;">Harga Satuan</th>
                    <th class="r" style="width:9%;">Qty</th>
                    <th class="r" style="width:20%;">Jumlah</th>
                </tr>
            </thead>
            <tbody>
                @foreach($items as $item)
                <tr>
                    <td>
                        {{ $item->product_name }}
                        @if($item->notes)<br><span class="muted">{{ $item->notes }}</span>@endif
                        @if($item->discount_amount > 0)<br><span class="muted">Diskon {{ $rp($item->discount_amount * $item->quantity) }}</span>@endif
                    </td>
                    <td class="r">
                        @if($item->discount_amount > 0)<span class="strike">{{ $rp($item->original_price) }}</span><br>@endif
                        {{ $rp($item->unit_price) }}
                    </td>
                    <td class="r">{{ rtrim(rtrim(number_format((float) $item->quantity, 2, ',', '.'), '0'), ',') }}</td>
                    <td class="r">{{ $rp($item->subtotal) }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>

        {{-- Catatan + Ringkasan --}}
        <div class="bottom">
            <div class="notes">
                @if($po->notes)
                <div class="label">Catatan / Ketentuan:</div>
                <div class="col-text">{!! nl2br(e($po->notes)) !!}</div>
                @endif
            </div>
            <div class="summary-cell">
                <table class="summary">
                    <tr><td>Sub-Total</td><td class="r">{{ $rp($po->subtotal) }}</td></tr>
                    @if($po->discount > 0)
                    <tr><td>Diskon</td><td class="r">-{{ $rp($po->discount) }}</td></tr>
                    @endif
                    @if($po->tax > 0)
                    <tr><td>Pajak</td><td class="r">{{ $rp($po->tax) }}</td></tr>
                    @endif
                    @if($po->shipping_cost > 0)
                    <tr><td>Ongkos Kirim</td><td class="r">{{ $rp($po->shipping_cost) }}</td></tr>
                    @endif
                    <tr class="total"><td>Total</td><td class="r">{{ $rp($po->total) }}</td></tr>
                </table>
            </div>
        </div>

        {{-- Metode Pembayaran / Dibuat Oleh --}}
        @if($hasBank || $preparedBy)
        <div class="cols payment">
            <div class="col">
                @if($hasBank)
                <div class="label">Metode Pembayaran</div>
                <div class="col-text">
                    Bank: {{ $bankInfo['bank_name'] }}<br>
                    @if(! empty($bankInfo['account_name']))Nama Rekening: {{ $bankInfo['account_name'] }}<br>@endif
                    @if(! empty($bankInfo['account_number']))Nomor Rekening: {{ $bankInfo['account_number'] }}@endif
                </div>
                @endif
            </div>
            <div class="col col-right">
                @if($preparedBy)
                <div class="label">Dibuat Oleh</div>
                <div class="col-text">
                    {{ $preparedBy['name'] }}<br>
                    {{ $preparedBy['role'] ? $preparedBy['role'].', ' : '' }}{{ $organization->name }}
                </div>
                @endif
            </div>
        </div>
        @endif
    </div>

    @if($isHtml)
    <div class="footer"><div class="footer-inner">{{ $footerParts ? implode('  |  ', $footerParts) : $organization->name }}</div></div>
    @endif
</body>
</html>

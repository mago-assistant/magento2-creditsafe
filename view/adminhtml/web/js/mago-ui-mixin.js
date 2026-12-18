/**
 * Copyright © Mago Assistant
 *
 * Registers the creditsafeReport answer widget: the credit report as a card with a table of key figures.
 *
 * The spec is the "widget" object of creditsafe_get_credit_report. Its values are privacy tokens that the
 * panel replaces by the real values after this has run, so they are only ever placed as text. A value that
 * is not a token of the expected type is left out: the model wrote it itself, and a card that looks like a
 * Creditsafe report may only show what Creditsafe returned.
 */
define([], () => {
    'use strict';

    // The labels follow the language of the question, not the one of the admin account, which is why they
    // are not in the i18n files: Magento only loads those for the admin's own locale.
    const LABELS = {
        en: {
            low: 'Low risk', medium: 'Medium risk', high: 'High risk', inactive: 'Not active', unrated: 'Not rated',
            warning: 'Creditsafe reports this company as no longer active.',
            status: 'Status', rating: 'Rating', limit: 'Recommended credit limit', payment: 'Payment behaviour',
            days: 'days beyond terms', industry: 'industry', date: 'Report date', figures: 'Key figures',
            none: 'Not available from Creditsafe', revenue: 'Revenue', operating_profit: 'Operating profit',
            profit_after_tax: 'Profit after tax', shareholders_equity: 'Equity', working_capital: 'Working capital'
        },
        nl: {
            low: 'Laag risico', medium: 'Gemiddeld risico', high: 'Hoog risico', inactive: 'Niet actief',
            unrated: 'Geen beoordeling',
            warning: 'Volgens Creditsafe is dit bedrijf niet meer actief.',
            status: 'Status', rating: 'Beoordeling', limit: 'Aanbevolen kredietlimiet', payment: 'Betaalgedrag',
            days: 'dagen na de betaaltermijn', industry: 'branche', date: 'Rapportdatum', figures: 'Kerncijfers',
            none: 'Niet beschikbaar bij Creditsafe', revenue: 'Omzet', operating_profit: 'Bedrijfsresultaat',
            profit_after_tax: 'Winst na belasting', shareholders_equity: 'Eigen vermogen',
            working_capital: 'Werkkapitaal'
        },
        de: {
            low: 'Geringes Risiko', medium: 'Mittleres Risiko', high: 'Hohes Risiko', inactive: 'Nicht aktiv',
            unrated: 'Nicht bewertet',
            warning: 'Laut Creditsafe ist dieses Unternehmen nicht mehr aktiv.',
            status: 'Status', rating: 'Bewertung', limit: 'Empfohlenes Kreditlimit', payment: 'Zahlungsverhalten',
            days: 'Tage über Zahlungsziel', industry: 'Branche', date: 'Berichtsdatum', figures: 'Kennzahlen',
            none: 'Bei Creditsafe nicht verfügbar', revenue: 'Umsatz', operating_profit: 'Betriebsergebnis',
            profit_after_tax: 'Gewinn nach Steuern', shareholders_equity: 'Eigenkapital',
            working_capital: 'Betriebskapital'
        },
        fr: {
            low: 'Risque faible', medium: 'Risque moyen', high: 'Risque élevé', inactive: 'Inactive',
            unrated: 'Non notée',
            warning: 'Selon Creditsafe, cette entreprise n’est plus active.',
            status: 'Statut', rating: 'Notation', limit: 'Limite de crédit recommandée',
            payment: 'Comportement de paiement', days: 'jours au-delà de l’échéance', industry: 'secteur',
            date: 'Date du rapport', figures: 'Chiffres clés', none: 'Non disponibles chez Creditsafe',
            revenue: 'Chiffre d’affaires', operating_profit: 'Résultat d’exploitation',
            profit_after_tax: 'Résultat après impôt', shareholders_equity: 'Capitaux propres',
            working_capital: 'Fonds de roulement'
        },
        es: {
            low: 'Riesgo bajo', medium: 'Riesgo medio', high: 'Riesgo alto', inactive: 'Inactiva',
            unrated: 'Sin calificación',
            warning: 'Según Creditsafe, esta empresa ya no está activa.',
            status: 'Estado', rating: 'Calificación', limit: 'Límite de crédito recomendado',
            payment: 'Comportamiento de pago', days: 'días después del vencimiento', industry: 'sector',
            date: 'Fecha del informe', figures: 'Cifras clave', none: 'No disponibles en Creditsafe',
            revenue: 'Ingresos', operating_profit: 'Resultado de explotación',
            profit_after_tax: 'Beneficio después de impuestos', shareholders_equity: 'Patrimonio neto',
            working_capital: 'Capital circulante'
        }
    };

    const RISKS = {
        low: {label: 'low', icon: '🟢', tone: 'ok'},
        medium: {label: 'medium', icon: '🟠', tone: 'warn'},
        high: {label: 'high', icon: '🔴', tone: 'danger'},
        inactive: {label: 'inactive', icon: '🔴', tone: 'danger'}
    };

    const FIGURES = ['revenue', 'operating_profit', 'profit_after_tax', 'shareholders_equity', 'working_capital'];

    /** The token type each field gets from the tool's field classification */
    const TOKEN_TYPES = {
        name: 'name',
        status: 'status',
        rating: 'rating',
        score: 'score',
        rating_description: 'rating',
        credit_limit: 'amount',
        days_beyond_terms: 'days',
        industry_days_beyond_terms: 'days',
        report_date: 'date',
        year_end: 'date',
        ...Object.fromEntries(FIGURES.map((figure) => [figure, 'amount']))
    };

    const tokensOf = (values) => Object.fromEntries(Object.entries(TOKEN_TYPES).map(([field, type]) => [
        field,
        typeof values?.[field] === 'string' && new RegExp(`^mago://${type}_\\d+$`).test(values[field])
            ? values[field]
            : ''
    ]));

    const languageOf = (lang) => [lang, document.documentElement.lang]
        .map((code) => String(code ?? '').slice(0, 2).toLowerCase())
        .find((code) => Object.hasOwn(LABELS, code)) ?? 'en';

    const badgeOf = (risk, labels) => {
        if (!Object.hasOwn(RISKS, risk)) {
            return {text: labels.unrated};
        }

        const {label, icon, tone} = RISKS[risk];

        return {text: `${icon} ${labels[label]}`, tone};
    };

    const paymentOf = (report, labels) => {
        if (!report.days_beyond_terms) {
            return null;
        }

        const days = `${report.days_beyond_terms} ${labels.days}`;

        return report.industry_days_beyond_terms
            ? `${days} (${labels.industry}: ${report.industry_days_beyond_terms})`
            : days;
    };

    const tableOf = (MagoUI, years, labels) => {
        const rows = FIGURES
            .filter((figure) => years.some((year) => year[figure]))
            .map((figure) => Object.fromEntries([
                ['figure', labels[figure]],
                ...years.map((year, index) => [`year${index}`, year[figure] || '–'])
            ]));

        return rows.length === 0 ? null : MagoUI.table({
            columns: [
                {key: 'figure', label: labels.figures},
                ...years.map((year, index) => ({key: `year${index}`, label: year.year_end, align: 'right'}))
            ],
            rows
        });
    };

    return (MagoUI) => {
        MagoUI.register('creditsafeReport', (spec) => {
            const lang = languageOf(spec.lang);
            const labels = LABELS[lang];
            const report = {risk: spec.risk, ...tokensOf(spec)};
            const years = (Array.isArray(spec.years) ? spec.years : [])
                .map(tokensOf)
                .filter((year) => year.year_end)
                .slice(0, 2);
            const table = tableOf(MagoUI, years, labels);
            const rows = [
                {label: labels.status, value: report.status},
                {
                    label: labels.rating,
                    value: [report.rating, report.score, report.rating_description].filter(Boolean).join(' · ')
                },
                {label: labels.limit, value: report.credit_limit, strong: true},
                {label: labels.payment, value: paymentOf(report, labels)},
                {label: labels.date, value: report.report_date},
                {label: labels.figures, value: table ? null : labels.none}
            ].filter(({value}) => value);

            // The class of the panel's own answer wrapper gives the cards the same spacing
            const widget = MagoUI.el('div', 'mago-answer', [
                report.risk === 'inactive' ? MagoUI.callout({tone: 'danger', text: labels.warning}) : null,
                MagoUI.record({title: report.name, badge: badgeOf(report.risk, labels), rows}),
                table
            ]);
            widget.lang = lang;

            return widget;
        });

        return MagoUI;
    };
});

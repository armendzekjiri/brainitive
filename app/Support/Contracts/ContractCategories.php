<?php

namespace App\Support\Contracts;

/**
 * The built-in categories of contracts (v1.56.0). A contract has exactly one (`contracts.category`). They are not
 * stored and not editable: a list everyone shares makes the category filter and later reports comparable. People
 * sort their own way with collections.
 *
 * `icon` is the name of a Lucide icon; the page maps it to the component (components/contracts/shared.tsx —
 * a new icon here needs an entry there).
 */
final class ContractCategories
{
    public const DEFAULT = 'other';

    /** key => [label, icon, color], in the order the page lists them. */
    public const ALL = [
        'domains' => ['label' => 'Domains', 'icon' => 'Globe', 'color' => '#0E83DC'],
        'hosting' => ['label' => 'Hosting', 'icon' => 'Server', 'color' => '#4F9A2E'],
        'software' => ['label' => 'Software & AI', 'icon' => 'Sparkles', 'color' => '#7C3AED'],
        'telecom' => ['label' => 'Phone & internet', 'icon' => 'Smartphone', 'color' => '#0891B2'],
        'insurance' => ['label' => 'Insurance', 'icon' => 'ShieldCheck', 'color' => '#D97706'],
        'streaming' => ['label' => 'Streaming & media', 'icon' => 'Tv', 'color' => '#DB2777'],
        'utilities' => ['label' => 'Utilities', 'icon' => 'Zap', 'color' => '#CA8A04'],
        'memberships' => ['label' => 'Memberships', 'icon' => 'IdCard', 'color' => '#059669'],
        'rent' => ['label' => 'Rent & leasing', 'icon' => 'KeyRound', 'color' => '#B45309'],
        'finance' => ['label' => 'Banking & finance', 'icon' => 'Landmark', 'color' => '#475569'],
        'other' => ['label' => 'Other', 'icon' => 'FileText', 'color' => '#64748B'],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    public static function label(?string $key): string
    {
        return self::ALL[$key ?? '']['label'] ?? self::ALL[self::DEFAULT]['label'];
    }

    /**
     * For the page, with how many contracts each has.
     *
     * @param  array<string, int>  $counts
     * @return list<array{key: string, label: string, icon: string, color: string, contracts_count: int}>
     */
    public static function forPage(array $counts = []): array
    {
        $list = [];
        foreach (self::ALL as $key => $category) {
            $list[] = ['key' => $key, ...$category, 'contracts_count' => (int) ($counts[$key] ?? 0)];
        }

        return $list;
    }
}

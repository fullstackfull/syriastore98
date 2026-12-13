#!/usr/bin/env python3
"""Mutations for the KYC-001 / GAP-379 reachability slice (lane i-saas)."""
import os, re, subprocess, sys

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))
TEST = 'tests/Feature/Kyc/KycAccessSeedingAndReachabilityTest.php'

MUTANTS = [
    ('entry removed entirely',
     'app/Listeners/CompanyMenuListener.php',
     lambda s: re.sub(r"\n        \$kycUser = auth\(\)->user\(\);.*?\n        \}\n", "\n", s, flags=re.S)),

    ('gate removed: the entry is added unconditionally',
     'app/Listeners/CompanyMenuListener.php',
     lambda s: s.replace(
         "if ($kycStoreId !== null && \\App\\Services\\Kyc\\KycAccess::permitsOwnDocuments($kycUser, $kycStoreId)) {",
         "if (true) {")),

    ('gate narrowed to ownership only, dropping the staff limb',
     'app/Listeners/CompanyMenuListener.php',
     lambda s: s.replace(
         "if ($kycStoreId !== null && \\App\\Services\\Kyc\\KycAccess::permitsOwnDocuments($kycUser, $kycStoreId)) {",
         "if ($kycStoreId !== null && $kycUser && (int) $kycUser->id === (int) ($kycUser->created_by ?? 0)) {")),

    ('route repointed to the operator queue',
     'app/Listeners/CompanyMenuListener.php',
     lambda s: s.replace("'route' => 'kyc.index',", "'route' => 'kyc.queue',")),

    ('permission row no longer seeded',
     'app/Models/Utility.php',
     lambda s: s.replace("            \\App\\Services\\Kyc\\KycAccess::PERMISSION,\n        ];",
                         "        ];")),

    ('permission also GRANTED to the shared company admin role',
     'app/Models/Utility.php',
     lambda s: s.replace('''        $companyNewPermission = [
            "Manage Dashboard",''', '''        $companyNewPermission = [
            \\App\\Services\\Kyc\\KycAccess::PERMISSION,
            "Manage Dashboard",''')),

    ('zone placement removed',
     'config/merchant-navigation.php',
     lambda s: s.replace("'plan', 'storeverification',", "'plan',")),
]


def run():
    results = []
    for label, rel, mutate in MUTANTS:
        path = os.path.join(ROOT, rel)
        original = open(path).read()
        mutated = mutate(original)
        if mutated == original:
            results.append((label, 'NOT APPLIED — the anchor text is gone; re-point this mutation'))
            continue
        st = os.stat(path)
        try:
            open(path, 'w').write(mutated)
            os.utime(path, (st.st_atime, st.st_mtime + 1))
            subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT,
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            p = subprocess.run(['php', 'artisan', 'test', TEST],
                               cwd=ROOT, capture_output=True, text=True)
            caught = p.returncode != 0
            results.append((label, 'CAUGHT' if caught else '*** SURVIVED ***'))
        finally:
            open(path, 'w').write(original)
            os.utime(path, (st.st_atime, st.st_mtime))
            subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT,
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for label, verdict in results:
        print(f'{verdict:20} {label}')
    return 0 if all(v == 'CAUGHT' for _, v in results) else 1


if __name__ == '__main__':
    sys.exit(run())

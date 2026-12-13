import { test, expect } from '@playwright/test';

test('manager can log in and open core operational pages', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => {
        if (message.type() === 'error') {
            errors.push(message.text());
        }
    });

    await page.goto('/login');
    await page.fill('#email', 'e2e@example.com');
    await page.fill('#password', 'password');
    await page.click('[data-test="login-button"]');
    await page.waitForURL('**/dashboard');

    const paths = [
        '/dashboard',
        '/sales',
        '/purchases',
        '/products',
        '/warehouses',
        '/inventory/transfers',
        '/receipts',
        '/payments',
        '/reports',
        '/reports/reconciliation',
        '/reports/goods-in-transit',
        '/reports/tax',
        '/inventory/cardex',
        '/audit-logs',
        '/settings/company',
        '/settings/backups',
        '/settings/cutover-readiness',
    ];

    for (const path of paths) {
        const response = await page.goto(path);
        expect(
            response?.status(),
            `unexpected status for ${path}`,
        ).toBeLessThan(400);
        await expect(
            page.locator('body'),
            `blank page for ${path}`,
        ).not.toHaveText('');
        await expect(
            page.locator('body'),
            `server error for ${path}`,
        ).not.toContainText('Server Error');
    }

    expect(errors, `browser errors: ${errors.join(' | ')}`).toEqual([]);
});

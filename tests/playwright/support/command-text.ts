import type { Locator, Page } from '@playwright/test';

/** The text of a `setup_command` copy item, named by its copy button's accessible label. */
export function commandText(scope: Page | Locator, label: string): Promise<string> {
  return scope.locator(`xpath=.//div[@x-data][.//button[@aria-label="${label}"]]//code`).innerText();
}

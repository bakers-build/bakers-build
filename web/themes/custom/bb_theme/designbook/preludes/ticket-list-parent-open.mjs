// Desktop frame, then the parent facet's popover opened the way a click opens it.
export default async (page) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  const trigger = page.locator('[data-option-picker-name="parent"] [data-option-picker-trigger]');
  await trigger.click();
  await page.locator('[data-option-picker-name="parent"] [data-option-picker-trigger][aria-expanded="true"]').waitFor();
};

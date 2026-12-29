// An element shot moves the open dialog to the top left, where its centring would push it out of
// the picture, and records the whole viewport: undo the centring and fit the viewport's height.
export default async (page) => {
  const height = await page.locator('dialog[open]').first().evaluate((dialog) => {
    Object.assign(dialog.style, { margin: '0', translate: 'none', transform: 'none', maxHeight: 'none' });
    return Math.ceil(dialog.getBoundingClientRect().height);
  });
  await page.setViewportSize({ width: page.viewportSize().width, height });
};

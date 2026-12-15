const { withSession, url } = require('./session');

function expectContains(haystack, needle, label) {
  if (!haystack.includes(needle)) {
    throw new Error(`Expected ${label} to contain: ${needle}`);
  }
}

withSession(async (page) => {
  const pagePath = process.env.PAGE_PATH || 'index.php';
  await page.goto(url(pagePath), { waitUntil: 'domcontentloaded' });

  const title = await page.title();
  const body = await page.locator('body').innerText();

  if (process.env.EXPECT_TITLE) {
    expectContains(title, process.env.EXPECT_TITLE, 'title');
  }

  for (const key of ['EXPECT_TEXT', 'EXPECT_TEXT_2', 'EXPECT_TEXT_3']) {
    if (process.env[key]) {
      expectContains(body, process.env[key], 'body');
    }
  }

  console.log(`ok ${pagePath}`);
}).catch((error) => {
  console.error(error.stack || String(error));
  process.exit(1);
});

import { expect, test } from "@playwright/test";
import { login } from "./helpers";

test("employee sees one Christmas gift per login and can reopen it manually", async ({ page }) => {
  await page.clock.setFixedTime(new Date("2026-12-24T10:00:00+07:00"));
  await login(page, "assistant");
  const gift = page.getByRole("dialog", { name: "Bạn có quà từ KPS!" });
  const letter = page.getByRole("dialog", { name: "Merry Christmas" });
  await expect(gift).toBeVisible();
  await gift.getByRole("button", { name: "Để sau" }).click();
  await page.reload();
  await expect(page.getByRole("button", {name:"Mở quà Giáng sinh"})).toBeVisible();
  // Allow the scheduled presentation window to elapse before checking for a repeat.
  await page.waitForTimeout(1500);
  await expect(gift).not.toBeVisible();
  await page.getByRole("button", {name:"Mở quà Giáng sinh"}).click();
  await gift.getByRole("button", {name:"Mở quà ngay"}).click();
  await expect(letter).toBeVisible();
  await page.keyboard.press("Escape");
  await page.getByRole("button", {name:"Xem lại thiệp Giáng sinh"}).click();
  await expect(letter).toBeVisible();
  await letter.getByRole("button", {name:"Đóng thiệp"}).click();
  await page.locator("header .dropdown-toggle").last().click();
  await page.getByRole("button",{name:"Đăng xuất", exact:true}).click();
  await expect(page).toHaveURL(/\/login$/);
  await login(page,"assistant");
  await expect(gift).toBeVisible();
});

test("the holiday UI retires at midnight in Vietnam",async ({page})=>{
  await page.clock.setFixedTime(new Date("2026-12-26T00:00:00+07:00"));
  await login(page,"assistant");
  await expect(page.locator("header")).toBeVisible();
  await expect(page.locator(".christmas-trigger, .christmas-dialog")).toHaveCount(0);
});

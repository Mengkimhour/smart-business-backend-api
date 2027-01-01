# Checking old data

Versions before 2027-01-01 had mistakes that could leave wrong records in the database. The new version stops new mistakes, but it does **not** change old records, because only a person can decide what really happened.

```bash
php artisan data:reconcile                 # all businesses, the first 20 records of each check
php artisan data:reconcile --business=1 --limit=200
php artisan data:reconcile --json > reconcile.json
```

The command only reads. Run it on a copy of the database first if you want to be extra careful.

**Before you correct anything:** make a backup, write down who decided what, and correct records with the normal pages (adjust stock, refund, edit expense), so the change is in the history.

| Check | What happened | What to do |
| --- | --- | --- |
| Sales made in the old "Refund" mode | The old "Return / Refund" button saved a normal sale: money and tax too high, stock too low. | Compare with the paper receipts. If it was a return: first cancel this wrong sale (**Orders → Cancel order**), then open the original order and use **Return / refund**. The second step is needed too, because the cancel only removes the mistake. If the original order cannot be found, adjust the stock and note the reason. |
| Completed orders marked "refunded" without a refund record | A cancelled order was opened again. | Find out if the customer has the goods. If not, cancel the order. |
| Orders whose stock was returned more than once | An order was cancelled, opened and cancelled again. | Count the products and correct the number with **Inventory → Adjust stock**. |
| Payments without an order or purchase | The order was deleted. | Keep the payment. Note the reason for your accountant. |
| Possible duplicate sales | The same cart was sent twice within 60 seconds. | Compare with the cash count of that day. Cancel the duplicate. Two customers can also buy the same products, so check first. |
| Stock changed by saving the product form | Editing a product could add the stock of other branches. | Count the product in that branch and adjust the stock. |
| Stock that is different from the last stock movement | The stock was changed without a history record. | Count the product and adjust the stock. |
| Stock that is different from the sum of all its movements | Older versions saved the first stock of a product without a movement. | Nothing is wrong if the last movement is right. Otherwise count the product and adjust the stock. |
| Stock below zero | An old version allowed it. The database now refuses new negative stock, but it does not change the old row. | Count the product and adjust the stock. |
| Paid orders that were cancelled without a refund record | Old versions removed the sale from the day it was made. The report of that day is too low. | Compare with the cash count. Old reports are not changed. New cancellations have a refund record on their own day. |
| Completed orders without a known payment day | The old version did not save the day. | Nothing. They stay on the day the order was made. |
| Orders of a deleted customer | The name was not saved on the order. | Nothing. The name cannot be found again. New orders keep it. |
| Products with the same barcode | The old version accepted the same barcode twice. Nothing was merged or deleted. | Look at both products and correct the wrong barcode. Until then the scanner finds the older product. |
| Products whose average cost cannot be calculated from the history | Goods were received at another cost before the system calculated an average. Old profit is not changed. | Look at the newest invoices. If the cost is wrong, type the right one in the product form. The change is saved in the cost history. |
| Active users without a branch | The business has several branches, and this person belongs to none. | Choose a branch on the **Users** page, or give the role the permission "All branches". |
| Emails with an unknown result | The mail server did not answer after it got the whole email. | Look in the "Sent" folder, then run `php artisan emails:resolve ID sent` or `not-sent`. |
| KHR expenses that were probably saved in riel instead of USD | An amount in riel was saved as USD, so the profit is much too low. | Edit the expense: choose KHR and type the riel amount again. |
| Cancelled purchases that were added to the stock | A purchase was received after it was cancelled. | Ask if the goods came. If not, adjust the stock. |
| Purchases marked "partial" without a known paid amount | The old version did not save how much was paid. | Look up the payments and record them with **Purchases → Record payment**. |
| Old QR payments that need a decision | Bakong KHQR was removed before the payment had a final result. | See [Old QR payments](#old-qr-payments). |
| Images still saved as text in the database | The old version kept images inside the tables. | `php artisan images:migrate --dry-run`, then without `--dry-run`. |
| Users without a role | Their role was deleted. They cannot do anything. | Give them a role on the **Users** page. |
| Accounts with the same email in different upper and lower case | Two accounts look the same at sign-in. | Decide which one is used. Change the email of the other one or set it to inactive. |

## Old QR payments

Bakong KHQR was removed on 2027-01-01. The system cannot ask the bank any more, so it never decides about an open QR payment. The order stays open and its stock stays reserved until a person decides.

```bash
php artisan payments:unresolved
php artisan payments:unresolved --business=1 --json > unresolved.json
```

The command only reads. For each payment it shows the order, payment status, transaction reference, amount, currency, reserved stock and date.

**Before the update:** if the old version was connected to the real bank, stop QR sales first and let its scheduler finish the open payments. Then make a backup and update.

| Reason in the list | What to do |
| --- | --- |
| `waiting for a decision` | Look for the amount and the time on the bank statement. Then open **Orders**, filter by **Review payment**, and choose **Review old QR payment**. Money received: approve with the bank reference. The order is completed. No money: reject. The order is cancelled and the stock comes back once. |
| `closed without a last bank check` | The order is already cancelled, but the customer may have paid in the last second. If the money is on the statement, return it and write it down. The stock is already back, so do not change it. |

Approve needs the permission `payments.approve`, reject needs `payments.reject`. Both are saved in the activity log. The old merchant account of each business is in the activity log too (`bakong.settings_archived`).

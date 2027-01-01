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
| KHR expenses that were probably saved in riel instead of USD | An amount in riel was saved as USD, so the profit is much too low. | Edit the expense: choose KHR and type the riel amount again. |
| Cancelled purchases that were added to the stock | A purchase was received after it was cancelled. | Ask if the goods came. If not, adjust the stock. |
| Purchases marked "partial" without a known paid amount | The old version did not save how much was paid. | Look up the payments and record them with **Purchases → Record payment**. |
| QR payments that need a decision | The bank gave no clear answer. | Look at the bank account, then use **Orders → Review payment**. |
| Images still saved as text in the database | The old version kept images inside the tables. | `php artisan images:migrate --dry-run`, then without `--dry-run`. |
| Users without a role | Their role was deleted. They cannot do anything. | Give them a role on the **Users** page. |
| Accounts with the same email in different upper and lower case | Two accounts look the same at sign-in. | Decide which one is used. Change the email of the other one or set it to inactive. |

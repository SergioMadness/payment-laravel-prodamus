Payment driver for [payment-laravel](https://github.com/SergioMadness/payment-laravel) to pay through [Prodamus](https://help.prodamus.ru/payform/tekhnicheskaya-dokumentaciya)
====

[![Latest Stable Version](https://poser.pugx.org/professionalweb/payment-laravel-prodamus/v/stable)](https://packagist.org/packages/professionalweb/payment-laravel-prodamus)
[![License](https://poser.pugx.org/professionalweb/payment-laravel-prodamus/license)](https://packagist.org/packages/professionalweb/payment-laravel-prodamus)
[![Latest Unstable Version](https://poser.pugx.org/professionalweb/payment-laravel-prodamus/v/unstable)](https://packagist.org/packages/professionalweb/payment-laravel-prodamus)


Requirements
------------
 - Laravel 10–13 with its supported PHP version

Dependencies
------------
 - [payment-laravel](https://github.com/SergioMadness/payment-laravel)


Installation
------------
Module is available through [composer](https://getcomposer.org/)

composer require professionalweb/payment-laravel-prodamus "dev-develop"

Alternatively you can add the following to the `require` section in your `composer.json` manually:

```json
"professionalweb/payment-laravel-prodamus": "dev-develop"
```
Run `composer update` afterwards.


Payment links and notifications
-------------------------------

Configure `payment.prodamus` with the payment page `domain` (for example `https://school.payform.ru/`) and the page's `secret`. Keep the secret on the server. For a shared integration use the `sys` code issued by Prodamus and set `notificationUrl` to a public HTTPS endpoint. Prodamus requires `sys` to use the notification URL from the request.

Pass a receipt whose line totals match the payment. The driver sends a signed [form request](https://help.prodamus.ru/payform/tekhnicheskaya-dokumentaciya/sozdanie-platezhnoy-ssylki) with `do=link` and `payments_limit=1`. It returns the HTTPS payment link or throws on failure. Redirect the buyer to the returned URL.

For a [payment webhook](https://help.prodamus.ru/payform/tekhnicheskaya-dokumentaciya/webhook-ob-oplate), read the original POST fields with `ProdamusDriver::notificationData($request)`. Pass them to `setResponse`, resolve the payment page for that order, and call `validate` with the same fields. The driver reads the `Sign` header from Laravel's current request.

| Link field | Notification field | Meaning |
| --- | --- | --- |
| `order_id` | `order_num` | Merchant order |
| `_param_payment_id` | `_param_payment_id` | Merchant payment attempt |
| — | `order_id` | Prodamus transaction |

Check the amount and currency against the stored payment. Apply a verified `success` once, including when notifications arrive concurrently. Return HTTP 200 for processed notifications and valid retries. Reject invalid signatures. This driver handles one-time payments and rejects demo payments and subscription events.

The MIT License (MIT)
---------------------

Copyright (c) 2023 Sergey Zinchenko, [GetLMS](https://getlms.online)

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
    FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.

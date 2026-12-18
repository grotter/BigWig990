### integration

* [ProPublica Nonprofit Explorer API](https://projects.propublica.org/nonprofits/api)

* [GivingTuesday 990 Data Lake](https://990data.givingtuesday.org/) (filing index and XML)
* [IRS Form 990 e-file indices](https://www.irs.gov/charities-non-profits/form-990-series-downloads) (filings since 2023)

### IRS index

Recent filings are looked up in `php/data/irs-index.sqlite`. Build it once, then refresh it weekly with cron. Requires PHP 7.4+ with `curl` and `pdo_sqlite`.

```
0 4 * * 0 /usr/bin/php /var/www/html/grotter/bigwig990/update-irs-index.php
```

### todo

* Better smartphone layout


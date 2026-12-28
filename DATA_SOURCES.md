# Database choices and operator responsibilities

No provider data is included in this repository branch or its distribution.
The download commands are optional and run only when invoked. Decide which
source you can use and how to meet its terms before automating a download.

## IPLocate

The command `ip-lookup install iplocate` uses the **free IP to Country** file
from [IPLocate's GitHub mirror](https://github.com/iplocate/ip-address-databases/tree/main/ip-to-country).
The [publisher's terms for free databases](https://www.iplocate.io/legal/terms)
and [repository notice](https://github.com/iplocate/ip-address-databases#license-for-free-ip-address-databases)
identify [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/).
IPLocate requests a link in the application, product or website using the data.
Provide appropriate attribution, a license link and any supplied notices.
An unchanged file could carry the following credit.

> IP address data by [IPLocate.io](https://www.iplocate.io/) ·
> [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/) ·
> [Original database](https://github.com/iplocate/ip-address-databases)

The CLI prints a reminder. It cannot place credits in your application or
review the rights to your deployment. Keep notices with any copy you distribute.
Indicate changes and apply the license's ShareAlike terms when distributing
adapted data. Review the [legal code](https://creativecommons.org/licenses/by-sa/4.0/legalcode.en)
for your use case, including database rights. Paid products and APIs have
different terms.

The manager uses the public mirror and may lag the provider's direct download.
It reads a commit ID from `api.github.com` unless one is supplied, checks the
pointer from `raw.githubusercontent.com` and streams the matching file from
`media.githubusercontent.com`. It sends no visitor data. The provider may
change its terms or format for future files. Pin and review your updates.

## Other providers

Use an existing local country MMDB in accordance with its provider's terms.
Manage its updates separately. The CLI will not take ownership of an existing
unmanaged file. A readable MMDB alone does not establish accuracy, permission
to redistribute it, or suitability for a particular purpose.

> v2.0.14 ~ "libphonenumber 9.0.46: earlier versions have a security advisory"

# v2.0.14 — libphonenumber 9.0.46

## Security

- **`giggsey/libphonenumber-for-php` is now `^9.0.46`.** Every earlier version, 8.x included, is affected by [GHSA-3cvc-gvcf-v335](https://github.com/giggsey/libphonenumber-for-php/security/advisories/GHSA-3cvc-gvcf-v335) (quadratic run time in `findNumbers()`, medium), so Composer refuses to install them and an install of 2.0.13 or earlier no longer resolves.

## Changed

- libphonenumber 9 makes `PhoneNumberFormat` and `PhoneNumberType` enums.
  - `PhoneValidator::typeName()` takes a `PhoneNumberType` and returns its name.
  - `ParsePhone`'s `$format` parameters are documented as `PhoneNumberFormat`. Passing `PhoneNumberFormat::E164`, `NATIONAL` and so on works as before.

## Upgrade Steps

- No migration and no configuration.
- **Extensions** that use libphonenumber themselves must allow `^9.0.46`. Code that compares a number type or format with an integer must compare with the enum case instead.

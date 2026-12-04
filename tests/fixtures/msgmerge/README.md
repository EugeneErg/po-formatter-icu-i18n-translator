`de.msgmerge.po` is what GNU gettext's msgmerge 0.21 makes of `de.po` and `shop.pot`, keeping the previous msgid of a fuzzy entry (`--previous`) as `formatOverTemplate()` does:

```sh
msgmerge --previous --no-fuzzy-matching --no-wrap de.po shop.pot -o de.msgmerge.po
```

`MsgmergeConformanceTest` compares `formatOverTemplate()` with it.

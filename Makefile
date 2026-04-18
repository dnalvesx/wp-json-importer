PLUGIN_SLUG = ftd-importador-obras
OUT         = ../$(PLUGIN_SLUG).zip

.PHONY: zip test

zip:
	rm -f $(OUT)
	cd .. && zip -r $(PLUGIN_SLUG).zip $(PLUGIN_SLUG) \
		--exclude "*/.git/*"           \
		--exclude "*/.git"             \
		--exclude "*/.DS_Store"        \
		--exclude "*/tests/*"          \
		--exclude "*/tools/*"          \
		--exclude "*/.gitignore"       \
		--exclude "*/.phpunit.cache/*" \
		--exclude "*/phpunit.xml"      \
		--exclude "*/vendor/*"         \
		--exclude "*/composer.lock"
	@echo "Created: $(OUT)"
	@du -sh $(OUT)

test:
	php tests/smoke.php


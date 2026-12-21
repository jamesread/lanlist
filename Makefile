phpcs:
	./vendor/bin/phpcs

phpstan:
	./vendor/bin/phpstan analyse -c phpstan.neon

test: test-direct test-router

# Each request runs its .php file directly, as nginx does today.
test-direct:
	./vendor/bin/phpunit

# Every request goes through public/router.php, as it will once nginx sends requests there.
test-router:
	LANLIST_TEST_ROUTER=1 ./vendor/bin/phpunit

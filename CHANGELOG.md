### 1.2.0
* add Kustom elements and express buttons

### 1.1.6
* fix mangling of capture failed error message

### 1.1.5
* fix external payment using the generated Packstation delivery set

### 1.1.4
* cancel OSC PayPal Express session when entering Kustom checkout
* fix country-specific credentials
* fix array as query param in CountryList-selections

### 1.1.3
* fix order::execute failing (e.g. due to missing toc acceptance) causing a redirect to the homepage

### 1.1.2
* fix id not being set during user exists check if user is fake

### 1.1.1
* remove dead Kustom Instant Basket feature
* remove unused curls
* security hardening

### 1.1.0
* fix critical SQL injection vulnerability

### 1.0.5
* add rtoken to confirmation-call
* fix multiple orders with the same Kustom order id
* fix Kustom-portal link

### 1.0.4
* fix KCO compatibility issue for PayPal OSC Module v3.5.3
* add the selected payment method to the order and order confirmation email

### 1.0.3
* fix JS collisions for Kustom checkout and PayPal OSC module

### 1.0.2
* fix data collisions if Kustom checkout is opened in two separate tabs

### 1.0.1
* fix fakeuser login logic

### 1.0.0 
* Initial Release

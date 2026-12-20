// Menjalankan skrip pengisi slug (VendorResource::slugFromNameJs()) seperti di browser, untuk tes.
// Argumen JSON: { script, state, old, slug }.
// $state = nama baru, $old = nama sebelumnya (Alpine mengirim nilai awal field pada perubahan pertama),
// $get/$set = field slug. $wire proxy Livewire (mengabaikan set properti yang tidak dikenal) ikut di-stub.
// Mencetak slug sesudah skrip dijalankan.
const arg = JSON.parse(process.argv[2])

let slug = arg.slug
const $state = arg.state
const $old = arg.old
const $get = (k) => (k === 'slug' ? slug : undefined)
const $set = (k, v) => {
    if (k === 'slug') slug = v
}
const $wire = new Proxy({}, { set: () => true, get: () => undefined })

eval(arg.script)

process.stdout.write(slug)

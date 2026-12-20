// Menjalankan skrip pengisi slug (VendorResource::slugFromNameJs()) seperti di browser, untuk tes.
// Argumen JSON: { script, state, old, slug, wirePrev } (old/wirePrev null = undefined / belum ada).
// Mencetak slug sesudah skrip dijalankan.
const arg = JSON.parse(process.argv[2])

let slug = arg.slug
const $state = arg.state
const $old = arg.old === null ? undefined : arg.old
const $get = (k) => (k === 'slug' ? slug : undefined)
const $set = (k, v) => {
    if (k === 'slug') slug = v
}
const $wire = arg.wirePrev === null ? {} : { __sorotanNamePrev: arg.wirePrev }

eval(arg.script)

process.stdout.write(slug)

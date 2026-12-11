Deskripsi

menu baru di fayyfir 2, yaitu menu "Data Perusahaan".
menu ini adalah halaman yang menyimpan data-data dari perusahaan seperti No NPWP, email dan password nya dan lainnya
perusahaan (PT) bisa lebih dari 1, 1 PT Bisa banyak menyimpan data
bukan hanya PT, di halaman ini juga bisa menyimpan data personal seperti NPWP personal atau email personal
jadi di sini User bisa memilih nama label dan value nya juga. namun tetap memilki master data, seperti PT atau personal

task

1. jadi di halaman ini seperti halaman lain, ada tabel dan button create "Create Master Data"
2. jika button "Create Master Data" di klik maka akan keluar modal create yang berisi input
   1. master data
   2. button "add data" yang jika di klik terdapat input nama label dan value, jadi misal master datanya PT ABC, kemudian data nya ada label NO NPWP dan value nya
   3. data juga bisa memuat sub data, jadi misal 1 perusahaan memilki 5 email, berarti data = email dan sub data adalah 5 email tersebut beserta passwordnya. jadi dibawah input value tambahkan button text kecil dengan label "multiple data" yang jika di klik akan memunculkan input label dan value dan dibawahnya ada button plus yang akan menambahkan input label dan value lagi. input label ini berupa dropdown dan pada option paling bawah berisi "+ label" yang berisi input manual untuk memasukkan label baru dan akan disimpan di database, selain itu tambahkan button delete agar ketika batal bisa delete input yang terlanjur dibuka
3. table berisi kolom nama master data, tanggal dibuat, daftar label pada master data itu yang dipisahkan dengan tanda koma "," dan action yang berisi button delete dan detail yang hanya diwakilkan dengan icon (mata dan tong sampah)
4. untuk button delete berikan preventif berupa confirm seperti biasa
5. untuk button detail akan membuka modal yang mirip dengan create master data, hanya saja di sini kita bisa menambahkan, merubah dan menghapus data. jadi nanti tiap label beri icon delete agar bisa delete. dan paling bawah ada button simpan perubahan untuk menyimpan jika memang ada perubahan
6. rancang database nya sesuai task
7. catat perubahan database ke sebuah file bernama data-perusahaan.sql sehingga mudah saya terapkan di hosting

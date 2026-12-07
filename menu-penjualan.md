Deskripsi

1. menu ini ada di fayyfir2/abdul hadi/belanja bahan
2. ini adalah sistem penjualan untuk hasil produksi di halaman produksi
3. sistem ini juga bisa mengambil/menjual bahan yang ada di menu stok bahan
4. sistem ini juga menangani export jadi sistemnya lebih komplex
5. data pembeli/buyer diambil dari menu buyer
6. terdapat fitur DP dan cicilan
7. terdapat fitur pembuatan invoice

alur offering hingga penjualan khusus export

1. perusahaan berkomunikasi dengan calon buyer
2. perusahaan mengirim sample
3. buyer menyetujui pembelian
4. perusahaan mengirim performa invoice spesifikasi yang diinginkan (/performa Invoice SAHM 8)
5. buyer menyetujui dan memberikan DP
6. barang di produksi sesuai spesifikasi
7. barang selesai diproduksi
8. barang di kirim
9. pelunasan

task

1. halaman utama dari menu ini berisi table "Penjualan" yang berisi daftar penjualan
2. kolom dari table penjualan ini:
   - kode penjualan/id invoice
   - jenis transaksi (lokal/export)
   - nama barang
   - buyer
   - tanggal penjualan
   - Qty
   - jumlah transaksi
   - status (tampilkan status lunas jika lunas dan jika cicilan tampilkan sisa cicilan)
   - aksi, yang berisi:
     - detail (menampilkan halaman detail dari penjualan)
     - cetak invoice
     - hapus (penjualan yang dihapus maka barang dikembalikan ke stok)
3. terdapat button "tambah penjualan" dengan tipe dropdown yang berisi pilihan "penjualan lokal" dan "Export",
   - jika memilih penjualan export maka akan menuju halaman "Detail Penjualan Export" yang berisi:
     - Input:
       - Invoice No (PI No)
       - Invoice Date
       - buyer (dropdown, ambil data dari menu buyer)
       - Buyer Order No. (PO)
       - nama barang (dropdown, dengan option dari stok bahan dan hasil produksi)
       - HS Code
       - sumber barang:
         - terdapat 2 pilihan radio button untuk memilih pilihan yaitu (hasil produksi dan stok bahan)
         - jika memilih hasil produksi maka bahan yang terdapat di hasil produksi
         - jika memilih stok bahan maka diambil dari stok bahan
       - Detail packaging (textarea)
       - jumlah QTY (jumlah yang di inputkan otomatis akan memotong stok di stok bahan maupun di hasil produksi)
       - Jumlah Boxes/ BAG (number)
       - Dimension / Pack Size
       - harga jual per satuan (beri label keterangan kecil HPP barang dibawah input ini) dan label total harga jual
       - Net Weight (Tons NW)
       - kontainer size (dropdown, dengan pilihan "20 Feet" dan "40 Feet", optional)
       - Exporter's Ref (Opsional)
       - Buyer Order Date
       - Notifier 2 (Override) Terisi otomatis dari Menu Buyer, tapi tetap bisa diedit khusus untuk transaksi ini.
       - Pre-Carriage by (dropdown dengan option SEA / TRUCK / RAIL)
       - Vessel / Flight No
       - Place of Receipt (Default nya "Mojokerto")
       - Port of Loading (dropdown dengan isi yang dapat ditambahkan, di edit dan dihapus di dropdown nya (kiri berisi label kanan berisi button edit dan delete, option paling bawah berisi add data baru))
       - Place of Delivery (dropdown dengan isi yang dapat ditambahkan, di edit dan dihapus di dropdown nya (kiri berisi label kanan berisi button edit dan delete, option paling bawah berisi add data baru))
       - Country of Origin (Default Indonesia)
       - Country of Final Destination (isi dengan negara asal buyer)
       - Harga FOB per ton (currency dollar) tampilkan juga Total Amount nya
       - time of Delivery and Payment Term (text area, bisa menyesuaikan align)
       - pembayaran
         - ada radio button dengan pilihan (DP/Cicilan dan Lunas)
         - jika DP/Cicilan maka tampil input untuk DP yang sisanya akan dicicil
         - jika Lunas maka pembayaran sudah lunas
       - Additional Notes / Declaration (textarea)
       - notes (textarea)
       - terdapat button save
       - button "Cetak Performa Invoice" yang akan mencetak menjadi performa invoice
     - pada bagian bawah terdapat table "pelunasan" yang isinya mirip dengan sistem app.fayyfir/abdul-hadi/transaksi-rincian di kayu gaharu, hanya saja tambahkan pilihan untuk mengubah template invoice (pdf). sistem ini adalah untuk manajemen transaksi export (pelunasan DP) invoice penagihan. buat dalam bahasa Inggris

       \*semua input dalam halaman ini nullable karena bisa di isi secara bertahap, jika salah 1 input terisi maka dapat disimpan di database untuk batch penjualan tersebut, jika belum ada yang terisi tidak ada data yang masuk

     - button "Template Invoice" yang menampilkan modal "Template Invoice Performa Invoice" yang berisi
       - input file pdf
       - input nama template
       - button save
       - table CRUD template invoice
       - berikan button untuk preview

   - jika memilih penjualan lokal maka akan menuju halaman penjualan lokal
     - input:
       - generate otomatis id penjualan/invoice
       - nama barang (dropdown, dengan option dari stok bahan dan hasil produksi)
       - buyer (dropdown, ambil data dari menu buyer)
       - sumber barang:
         - terdapat 2 pilihan radio button untuk memilih pilihan yaitu (hasil produksi dan stok bahan)
         - jika memilih hasil produksi maka bahan yang terdapat di hasil produksi
         - jika memilih stok bahan maka diambil dari stok bahan
       - jumlah dikirim (ini akan mengurangi stok dari sumber)
       - jumlah tiba
       - harga jual per satuan (beri label keterangan kecil HPP barang dibawah input ini) dan label total harga jual (total harga jual ini awalnya mengacu pada jumlah dikirim, tapi jika jumlah tiba di isi maka akan mengacu pada jumlah tiba)
       - tanggal pengiriman
       - tanggal tiba
       - notes (textarea)
       - button save
         \*semua input dalam halaman ini nullable karena bisa di isi secara bertahap, jika salah 1 input terisi maka dapat disimpan di database untuk batch penjualan tersebut, jika belum ada yang terisi tidak ada data yang masuk
   - pada bagian bawah terdapat table "pelunasan" yang isinya mirip dengan sistem app.fayyfir/abdul-hadi/transaksi-rincian di kayu gaharu, hanya saja tambahkan pilihan untuk mengubah template invoice (pdf).
   - button "Template Invoice" yang menampilkan modal "Template Invoice Performa Invoice" yang berisi
     - input file pdf
     - input nama template
     - button save
     - table CRUD template invoice
     - berikan button untuk preview

4. halaman utama juga memiliki button "Data Bank" pada bagian atas yang jika di klik akan menuju halaman data bank:
   halaman data bank menampilkan table data bank dengan kolom
   - Company Name
   - USD Account Number
   - Swift Kode bank
   - Bank Name
   - Branch Bank

   \*semuanya nullable, tambahkan button untuk membuka modal input data tersebut

5. di halaman utama berikan input search dengan debounce untuk nama buyer, nama barang
6. filter berdasarkan:
   - jenis transaksi (lokal/internasional)
   - status (lunas/belum lunas)
7. semua perubahan database catat pada menu-penjualan.sql

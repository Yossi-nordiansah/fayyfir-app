Deskripsi

"Data Staff" adalah menu baru yang berada di level fayyfir1 dan fayyfir2, halaman ini hanya 1 dan bisa di akses dari halaman fayyfir2 maupun fayyfir2 dengan data yang sama, halaman ini berisi:

1. data staff
   yaitu menyimpan data-data dari staff
2. sistem penggajian
   memberikan informasi tracking gaji bulanan tiap staff, berisi status pelunasan, pencatatan lembur, pencatatan bonus, pelunasan Kasbon, Tunjangan hari raya dll
3. tracking kasbon (hutang)
   memberikan keterangan jumlah sisa hutang tiap staff

task

1. buatkan halaman utama menu ini, berisi sistem penggajian
2. dimana pada halaman ini berisi tabel "Gaji Bulan + (nama bulan ini)"
3. terdapat dropdown di bagian atas untuk filter bulan dan tahun (pisahkan keduanya)
4. tabel gaji ini berisi kolom:
   - Nama Karyawan
   - Divisi
   - Area
   - Gaji perbulan (staff itu)
   - Total Gaji
   - Tanggal Gajian (jika belum gajian maka kosongkan)
   - Aksi, berisi icon:
     - detail, menampilkan modal berisi:
       - detail gajian beserta tambahan rincian (misal lembur, bonus, dan lainnya)
       - Kasbon, jika staff memiliki kasbon maka tampilkan jumlahnya
       - pada bagian bawah Kasbon berikan input:
         - 2 radio button berisi label "Lunas" dan "Dicicil"
         - jika Lunas maka Kasbon dari staff otomatis 0.
         - Jika memilih dicicil maka akan keluar input "Jumlah Cicilan" dengan type number dan separator titik "." tiap 3 digit yang akan mengurangi jumlah kasbon dari staff, berikan button edit dan delete untuk input ini
     - tambah jumlah gaji (icon (+)) yang menampilkan modal input berisi tambahan gaji di bulan itu, isinya:
       - dropdown label (Bonus, Tunjangan, dan lainnya), option pada dropdown dapat di edit dan dihapus (sebelah kanan adalah keterangan option (label) sebelah kiri ada icon edit dan delete sehingga bisa di edit maupun delete di option itu), option paling bawah adalah "Tambahan Baru" yaitu input tipe text untuk menambahkan label baru. simpan di database
       - input "Jumlah" dengan type number dan separator titik "." tiap 3 digit
       - button (+ tambahan lain) yang membuka blok dropdown dan input Jumlah baru di bawahnya (jika tambahan jumlah gaji lebih dari 1)
5. tambahkan total gaji di bagian bawah tabel
6. buatkan search berdasarkan nama, divisi, area.
7. buatkan button "Data Staff" yang akan redirect ke halaman daftar staff
8. pada halaman daftar staff ini, buatkan button "tambah staff baru" yang jika di klik akan menampilkan sebuah modal form yang berisi:
   - Nama
   - No WhatsApp
   - Alamat
   - Tanggal Masuk
   - Area
   - Berkas (berkas ini type input file, dan bisa lebih dari 1 file. untuk menyimpan data identitas dan lainnya, berikan preview kecil setelah upload file)
   - Divisi (input dengan tipe dropdown yang berisi divisi tiap staff, option pada dropdown dapat di edit dan dihapus (sebelah kanan adalah keterangan option sebelah kiri ada icon edit dan delete sehingga bisa di edit maupun delete di option itu), option paling bawah adalah "add divisi" yaitu input tipe text untuk menambahkan divisi baru) simpan value option di database
   - jabatan (type text tapi ini optional (nullable))
   - gaji/bulan (berisi type number dengan separator titik "." tiap 3 digit)
9. untuk tabel daftar staff, berisi kolom
   - Nama
   - Area
   - Divisi
   - Jabatan
   - aksi (berisi 2 button yaitu detail dan delete (gunakan icon saja))
10. berikan kolom search untuk mencari berdasarkan nama, divisi, area pada tabel daftar staff
11. untuk button detail di kolom aksi, ketika di klik akan redirect ke halaman detail staff, isi halaman ini:
    - data staff sesuai input di modal form "tambah staff baru"
    - tambahkan input "tambah Kasbon" yaitu hutang karyawan, kasbon ini jumlahnya bisa berkurang/bertambah. 1 orang hanya memiliki 1 data kasbon, jadi di sini juga ada keterangan "Total Kasbon", yang bisa di edit dan untuk botton "tambah kasbon" jika di klik menampilkan modal untuk menambahkan jumlah kasbon berisi type number dan separator titik "." tiap 3 digit.
    - tanggal kasbon
    - rincian pelunasan kasbon, berupa tabel dengan isi
      - Tanggal
      - Jumlah
      - status (lunas/belum Lunas)
    - tambahkan button "Atur Kasbon" yang membuka modal dengan isi:
      - radio button berisi label "Lunas" dan "Dicicil"
        - jika Lunas maka Kasbon dari staff otomatis 0.
        - Jika memilih dicicil maka akan keluar input "Jumlah Cicilan" dengan type number dan separator titik "." tiap 3 digit yang akan mengurangi jumlah kasbon dari staff, berikan button edit dan delete untuk input ini
    - berikan input "Jadwalkan Gaji" yang berisi input type datetime, jika input ini di isi maka tiap tanggal tersebut gaji sudah otomatis terkirim sesuai jumlah gaji dari staff tersebut
    - data tracking gaji, pada bagian paling bawah tambahkan tabel "Riwayat Gaji + nama staff" untuk tracking gaji tiap staff yang berisi kolom:
      - bulan gajian
      - tanggal gajian (bisa nullable jika bulan tersebut belum gajian)
      - status (beri tanda checklist jika gaji sudah terkirim, jika belum kosongkan)
      - total jumlah gaji (jika ada bonus, lembur, tunjangan atau lainnya)
      - aksi yang berisi icon detail (gambar mata) yang jika diklik akan menampilkan modal "Rincian Gaji" berisi total jumlah gaji dan rinciannya
12. seluruh perubahan pada database catat pada file sistem_staff.sql

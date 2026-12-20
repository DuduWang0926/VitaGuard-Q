UPDATE users SET role='user',revision=revision+1 WHERE role IN ('patient','family');
